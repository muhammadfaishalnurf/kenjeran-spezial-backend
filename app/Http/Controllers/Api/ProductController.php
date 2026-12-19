<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sort = $request->validate([
            'sort_by' => ['nullable', 'in:name,stock'],
            'sort_direction' => ['nullable', 'in:asc,desc'],
        ]);
        $sortBy = $sort['sort_by'] ?? 'name';
        $sortDirection = $sort['sort_direction'] ?? 'asc';

        $products = Product::query()
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->toString();
                $query->where(function ($query) use ($search) {
                    $query->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->string('category')))
            ->when($request->boolean('low_stock'), fn ($query) => $query->whereColumn('stock', '<=', 'low_stock_threshold'))
            ->orderBy($sortBy, $sortDirection)
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));
        $products->getCollection()->each(fn (Product $product) => $product->append('photo_url'));

        return response()->json($products);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'regex:/^\d+$/', 'max:32', 'unique:products,code'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:120'],
            'pattern' => ['nullable', 'string', 'max:120'],
            'size' => ['nullable', 'string', 'max:80'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);
        unset($data['photo']);
        $photoPath = $this->storePhoto($request);

        try {
            $product = DB::transaction(function () use ($data, $request, $photoPath) {
                $initialStock = $data['stock'];
                unset($data['stock']);
                $product = Product::create($data + [
                    'stock' => $initialStock,
                    'photo_path' => $photoPath,
                ]);

                if ($initialStock > 0) {
                    $product->update(['stock_version' => 1]);
                    StockMovement::create([
                        'product_id' => $product->id,
                        'user_id' => $request->user()->id,
                        'type' => 'opening',
                        'quantity_delta' => $initialStock,
                        'stock_before' => 0,
                        'stock_after' => $initialStock,
                        'stock_version' => 1,
                        'source' => 'pos',
                        'reason' => 'Stok awal produk',
                    ]);
                }

                return $product->refresh()->append('photo_url');
            });
        } catch (Throwable $error) {
            if ($photoPath) {
                Storage::disk('public')->delete($photoPath);
            }

            throw $error;
        }

        return response()->json(['data' => $product], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'regex:/^\d+$/', 'max:32', 'unique:products,code,'.$product->id],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'category' => ['sometimes', 'required', 'string', 'max:120'],
            'pattern' => ['nullable', 'string', 'max:120'],
            'size' => ['nullable', 'string', 'max:80'],
            'cost_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'sale_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'required', 'integer', 'min:0'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_photo' => ['sometimes', 'boolean'],
        ]);
        $removePhoto = filter_var($data['remove_photo'] ?? false, FILTER_VALIDATE_BOOLEAN);
        unset($data['photo'], $data['remove_photo']);
        $oldPhotoPath = $product->photo_path;
        $newPhotoPath = $this->storePhoto($request);

        if ($newPhotoPath) {
            $data['photo_path'] = $newPhotoPath;
        } elseif ($removePhoto) {
            $data['photo_path'] = null;
        }

        try {
            $product->update($data);
        } catch (Throwable $error) {
            if ($newPhotoPath) {
                Storage::disk('public')->delete($newPhotoPath);
            }

            throw $error;
        }

        if ($oldPhotoPath && ($newPhotoPath || $removePhoto)) {
            Storage::disk('public')->delete($oldPhotoPath);
        }

        return response()->json(['data' => $product->refresh()->append('photo_url')]);
    }

    public function photo(Product $product): BinaryFileResponse
    {
        abort_unless($product->photo_path && Storage::disk('public')->exists($product->photo_path), 404);

        return response()->file(Storage::disk('public')->path($product->photo_path));
    }

    private function storePhoto(Request $request): ?string
    {
        if (! $request->hasFile('photo')) {
            return null;
        }

        $path = $request->file('photo')->store('products', 'public');
        if (! is_string($path)) {
            throw new \RuntimeException('Foto produk gagal disimpan.');
        }

        return $path;
    }

    public function destroy(Product $product): JsonResponse
    {
        if ($product->stock > 0) {
            return response()->json(['message' => 'Produk dengan stok tidak dapat dihapus. Sesuaikan stok terlebih dahulu.'], 422);
        }

        $product->delete();
        if ($product->photo_path) {
            Storage::disk('public')->delete($product->photo_path);
        }

        return response()->json(['message' => 'Produk diarsipkan.']);
    }
}
