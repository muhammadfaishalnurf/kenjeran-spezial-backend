<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OneDriveConnection;
use App\Services\MicrosoftGraphClient;
use App\Services\MicrosoftGraphException;
use App\Services\OneDriveStockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OneDriveController extends Controller
{
    public function status(): JsonResponse
    {
        $connection = $this->connection();

        return response()->json([
            'configured' => filled(config('services.microsoft_graph.client_id'))
                && filled(config('services.microsoft_graph.client_secret'))
                && filled(config('services.microsoft_graph.redirect_uri'))
                && filled(config('services.microsoft_graph.frontend_url')),
            'connected' => filled($connection->refresh_token),
            'account_name' => $connection->account_name,
            'account_email' => $connection->account_email,
            'workbook' => $connection->drive_item_id ? [
                'id' => $connection->drive_item_id,
                'name' => $connection->workbook_name,
            ] : null,
            'last_status' => $connection->last_status,
            'last_message' => $connection->last_message,
            'last_synced_at' => $connection->last_synced_at,
        ]);
    }

    public function connect(MicrosoftGraphClient $graph): JsonResponse
    {
        return response()->json([
            'authorization_url' => $graph->authorizationUrl($this->connection()),
        ]);
    }

    public function callback(Request $request, MicrosoftGraphClient $graph): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.microsoft_graph.frontend_url'), '/');
        $redirectUrl = $frontendUrl !== '' ? $frontendUrl : (string) config('app.url');
        $connection = $this->connection();
        $state = $request->query('state');
        $stateIsValid = is_string($state)
            && is_string($connection->oauth_state_hash)
            && $connection->oauth_state_expires_at?->isFuture()
            && hash_equals($connection->oauth_state_hash, hash('sha256', $state));

        if (! $stateIsValid) {
            return redirect()->away($redirectUrl.'/?onedrive=error');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            $connection->forceFill([
                'oauth_state_hash' => null,
                'oauth_state_expires_at' => null,
                'oauth_code_verifier' => null,
            ])->save();

            return redirect()->away($redirectUrl.'/?onedrive=error');
        }

        try {
            $graph->exchangeAuthorizationCode($connection, (string) $request->query('code'));
        } catch (\Throwable $error) {
            report($error);

            return redirect()->away($redirectUrl.'/?onedrive=error');
        }

        return redirect()->away($redirectUrl.'/?onedrive=connected');
    }

    public function files(MicrosoftGraphClient $graph): JsonResponse
    {
        return response()->json(['data' => $graph->listRootItems($this->connectedConnection())]);
    }

    public function selectFile(Request $request, MicrosoftGraphClient $graph): JsonResponse
    {
        $data = $request->validate([
            'drive_item_id' => ['required', 'string', 'max:255'],
        ]);
        $connection = $this->connectedConnection();
        $item = $graph->getItem($connection, $data['drive_item_id']);

        if (
            empty($item['file'])
            || strtolower(pathinfo($item['name'] ?? '', PATHINFO_EXTENSION)) !== 'xlsx'
        ) {
            return response()->json(['message' => 'Pilih file Excel dengan format .xlsx.'], 422);
        }

        $selected = DB::transaction(function () use ($connection, $item) {
            $lockedConnection = OneDriveConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($lockedConnection->sync_lock_expires_at?->isFuture()) {
                return false;
            }

            $lockedConnection->forceFill([
                'drive_item_id' => $item['id'],
                'workbook_name' => $item['name'],
                'workbook_etag' => $item['eTag'] ?? null,
                'last_status' => null,
                'last_message' => null,
                'last_synced_at' => null,
            ])->save();

            return true;
        });

        if (! $selected) {
            return response()->json(['message' => 'Tunggu sinkronisasi yang sedang berjalan selesai sebelum mengganti workbook.'], 409);
        }

        return response()->json([
            'workbook' => ['id' => $item['id'], 'name' => $item['name']],
        ]);
    }

    public function sync(OneDriveStockSyncService $sync): JsonResponse
    {
        try {
            return response()->json($sync->run());
        } catch (MicrosoftGraphException $error) {
            $status = $error->status === 412 ? 409 : ($error->status >= 500 ? 503 : 422);

            return response()->json(['message' => $error->getMessage()], $status);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'Sinkronisasi OneDrive gagal. Periksa status terakhir dan coba lagi.'], 500);
        }
    }

    public function disconnect(MicrosoftGraphClient $graph): JsonResponse
    {
        $disconnected = DB::transaction(function () use ($graph) {
            $connection = $this->connection();
            $connection = OneDriveConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($connection->sync_lock_expires_at?->isFuture()) {
                return false;
            }

            $graph->clearTokens($connection);

            return true;
        });

        if (! $disconnected) {
            return response()->json(['message' => 'Tunggu sinkronisasi yang sedang berjalan selesai sebelum melepas OneDrive.'], 409);
        }

        return response()->json(['message' => 'Akun OneDrive berhasil dilepas.']);
    }

    private function connection(): OneDriveConnection
    {
        return OneDriveConnection::firstOrCreate(['connection_key' => 'primary']);
    }

    private function connectedConnection(): OneDriveConnection
    {
        $connection = $this->connection();
        if (! $connection->refresh_token) {
            throw new MicrosoftGraphException('Hubungkan akun OneDrive terlebih dahulu.');
        }

        return $connection;
    }
}
