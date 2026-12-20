<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GoogleSheetsConnection;
use App\Models\GoogleSheetsStockState;
use App\Services\GoogleSheetsClient;
use App\Services\GoogleSheetsException;
use App\Services\GoogleSheetsStockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GoogleSheetsController extends Controller
{
    public function status(): JsonResponse
    {
        $connection = $this->connection();

        return response()->json([
            'configured' => filled(config('services.google_sheets.client_id'))
                && filled(config('services.google_sheets.client_secret'))
                && filled(config('services.google_sheets.redirect_uri'))
                && filled(config('services.google_sheets.frontend_url')),
            'connected' => filled($connection->refresh_token),
            'account_email' => $connection->account_email,
            'spreadsheet' => $connection->spreadsheet_id ? [
                'id' => $connection->spreadsheet_id,
                'title' => $connection->spreadsheet_title,
                'url' => $connection->spreadsheet_url,
            ] : null,
            'last_status' => $connection->last_status,
            'last_message' => $connection->last_message,
            'last_synced_at' => $connection->last_synced_at,
        ]);
    }

    public function connect(GoogleSheetsClient $google): JsonResponse
    {
        return response()->json([
            'authorization_url' => $google->authorizationUrl($this->connection()),
        ]);
    }

    public function callback(Request $request, GoogleSheetsClient $google): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.google_sheets.frontend_url'), '/');
        $redirectUrl = $frontendUrl !== '' ? $frontendUrl : (string) config('app.url');
        $connection = $this->connection();
        $state = $request->query('state');
        $stateIsValid = is_string($state)
            && is_string($connection->oauth_state_hash)
            && $connection->oauth_state_expires_at?->isFuture()
            && hash_equals($connection->oauth_state_hash, hash('sha256', $state));

        if (! $stateIsValid) {
            return redirect()->away($redirectUrl.'/?google_sheets=error');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            $connection->forceFill([
                'oauth_state_hash' => null,
                'oauth_state_expires_at' => null,
                'oauth_code_verifier' => null,
            ])->save();

            return redirect()->away($redirectUrl.'/?google_sheets=error');
        }

        try {
            $google->exchangeAuthorizationCode($connection, (string) $request->query('code'));
        } catch (\Throwable $error) {
            report($error);

            return redirect()->away($redirectUrl.'/?google_sheets=error');
        }

        return redirect()->away($redirectUrl.'/?google_sheets=connected');
    }

    public function selectSpreadsheet(Request $request, GoogleSheetsClient $google): JsonResponse
    {
        $data = $request->validate([
            'spreadsheet_url' => ['required', 'string', 'max:2048'],
        ]);
        $connection = $this->connectedConnection();
        $spreadsheetId = $google->spreadsheetIdFromUrl($data['spreadsheet_url']);
        $spreadsheet = $google->getSpreadsheetMetadata($connection, $spreadsheetId);
        $title = $spreadsheet['properties']['title'] ?? null;
        if (! is_string($title) || $title === '') {
            throw new GoogleSheetsException('Google tidak mengembalikan nama spreadsheet yang valid.', 422);
        }

        $selected = DB::transaction(function () use ($connection, $spreadsheetId, $title, $data) {
            $lockedConnection = GoogleSheetsConnection::query()
                ->whereKey($connection->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($lockedConnection->sync_lock_expires_at?->isFuture()) {
                return false;
            }

            if (
                filled($lockedConnection->spreadsheet_id)
                && $lockedConnection->spreadsheet_id !== $spreadsheetId
            ) {
                GoogleSheetsStockState::query()->delete();
            }

            $lockedConnection->forceFill([
                'spreadsheet_id' => $spreadsheetId,
                'spreadsheet_title' => $title,
                'spreadsheet_url' => $data['spreadsheet_url'],
                'last_status' => null,
                'last_message' => null,
                'last_synced_at' => null,
            ])->save();

            return true;
        });

        if (! $selected) {
            return response()->json(['message' => 'Tunggu sinkronisasi yang sedang berjalan selesai sebelum mengganti spreadsheet.'], 409);
        }

        return response()->json([
            'spreadsheet' => [
                'id' => $spreadsheetId,
                'title' => $title,
                'url' => $data['spreadsheet_url'],
            ],
        ]);
    }

    public function sync(GoogleSheetsStockSyncService $sync): JsonResponse
    {
        try {
            return response()->json($sync->run());
        } catch (GoogleSheetsException $error) {
            $status = $error->status === 409
                ? 409
                : ($error->status === 401 ? 401 : ($error->status >= 500 ? 503 : 422));

            return response()->json(['message' => $error->getMessage()], $status);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'Sinkronisasi Google Sheets gagal. Periksa status terakhir dan coba lagi.'], 500);
        }
    }

    public function disconnect(GoogleSheetsClient $google): JsonResponse
    {
        $disconnected = DB::transaction(function () use ($google) {
            $connection = $this->connection();
            $connection = GoogleSheetsConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($connection->sync_lock_expires_at?->isFuture()) {
                return false;
            }

            $google->clearTokens($connection);

            return true;
        });

        if (! $disconnected) {
            return response()->json(['message' => 'Tunggu sinkronisasi yang sedang berjalan selesai sebelum melepas akun Google.'], 409);
        }

        return response()->json(['message' => 'Akun Google berhasil dilepas.']);
    }

    private function connection(): GoogleSheetsConnection
    {
        return GoogleSheetsConnection::firstOrCreate(['connection_key' => 'primary']);
    }

    private function connectedConnection(): GoogleSheetsConnection
    {
        $connection = $this->connection();
        if (! $connection->refresh_token) {
            throw new GoogleSheetsException('Hubungkan akun Google terlebih dahulu.', 401);
        }

        return $connection;
    }
}
