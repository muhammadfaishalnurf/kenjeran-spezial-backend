<?php

namespace App\Services;

use App\Models\GoogleSheetsConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GoogleSheetsClient
{
    private const API_URL = 'https://sheets.googleapis.com/v4';
    private const SCOPES = 'openid email https://www.googleapis.com/auth/spreadsheets';

    public function authorizationUrl(GoogleSheetsConnection $connection): string
    {
        $state = Str::random(64);
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $connection->forceFill([
            'oauth_state_hash' => hash('sha256', $state),
            'oauth_state_expires_at' => now()->addMinutes(10),
            'oauth_code_verifier' => Crypt::encryptString($verifier),
        ])->save();

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->requiredConfig('client_id'),
            'redirect_uri' => $this->requiredConfig('redirect_uri'),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    public function exchangeAuthorizationCode(GoogleSheetsConnection $connection, string $code): void
    {
        if (! $connection->oauth_code_verifier) {
            throw new GoogleSheetsException('Verifikasi OAuth sudah kedaluwarsa. Hubungkan akun Google kembali.', 401);
        }

        $tokens = $this->requestTokens([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->requiredConfig('redirect_uri'),
            'code_verifier' => Crypt::decryptString($connection->oauth_code_verifier),
        ]);
        $this->storeTokens($connection, $tokens);
        $connection->forceFill([
            'oauth_state_hash' => null,
            'oauth_state_expires_at' => null,
            'oauth_code_verifier' => null,
        ])->save();

        $profile = Http::withToken(Crypt::decryptString($connection->access_token))
            ->acceptJson()
            ->timeout(20)
            ->get('https://openidconnect.googleapis.com/v1/userinfo');
        $this->throwIfFailed($profile);
        $email = $profile->json('email');
        $connection->forceFill([
            'account_email' => is_string($email) ? $email : null,
        ])->save();
    }

    public function clearTokens(GoogleSheetsConnection $connection): void
    {
        $connection->forceFill([
            'account_email' => null,
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'spreadsheet_id' => null,
            'spreadsheet_title' => null,
            'spreadsheet_url' => null,
            'oauth_state_hash' => null,
            'oauth_state_expires_at' => null,
            'oauth_code_verifier' => null,
            'last_status' => null,
            'last_message' => null,
            'last_synced_at' => null,
        ])->save();
    }

    public function spreadsheetIdFromUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (
            ! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== 'docs.google.com'
            || ! preg_match('~^/spreadsheets/d/([A-Za-z0-9_-]+)(?:/|$)~', $parts['path'] ?? '', $matches)
        ) {
            throw new GoogleSheetsException('Masukkan URL Google Sheets yang valid, misalnya https://docs.google.com/spreadsheets/d/ID/edit.', 422);
        }

        return $matches[1];
    }

    public function getSpreadsheetMetadata(GoogleSheetsConnection $connection, string $spreadsheetId): array
    {
        return $this->requestJson(
            'GET',
            '/spreadsheets/'.rawurlencode($spreadsheetId).'?'.http_build_query([
                'fields' => 'spreadsheetId,properties(title),sheets(properties(sheetId,title,hidden))',
            ]),
            null,
            $connection,
        );
    }

    public function ensureStockSheets(GoogleSheetsConnection $connection, string $spreadsheetId): void
    {
        $spreadsheet = $this->getSpreadsheetMetadata($connection, $spreadsheetId);
        $sheets = $spreadsheet['sheets'] ?? [];
        $byTitle = [];
        foreach ($sheets as $sheet) {
            $properties = $sheet['properties'] ?? [];
            if (isset($properties['title'])) {
                $byTitle[$properties['title']] = $properties;
            }
        }

        $requests = [];
        if (! isset($byTitle['Stock'])) {
            $renameDefault = count($byTitle) === 1 && isset($byTitle['Sheet1']);
            if ($renameDefault) {
                $defaultValues = $this->getValues($connection, $spreadsheetId, 'Sheet1!A:Z');
                $renameDefault = $defaultValues === [];
            }

            if ($renameDefault) {
                $requests[] = [
                    'updateSheetProperties' => [
                        'properties' => [
                            'sheetId' => $byTitle['Sheet1']['sheetId'],
                            'title' => 'Stock',
                        ],
                        'fields' => 'title',
                    ],
                ];
            } else {
                throw new GoogleSheetsException(
                    "Tab 'Stock' tidak ditemukan. Ganti nama tab data stok menjadi 'Stock' sebelum sinkronisasi.",
                    409,
                );
            }
        }

        if (! isset($byTitle['__POS_META'])) {
            $requests[] = ['addSheet' => ['properties' => ['title' => '__POS_META', 'hidden' => true]]];
        } elseif (! ($byTitle['__POS_META']['hidden'] ?? false)) {
            $requests[] = [
                'updateSheetProperties' => [
                    'properties' => [
                        'sheetId' => $byTitle['__POS_META']['sheetId'],
                        'hidden' => true,
                    ],
                    'fields' => 'hidden',
                ],
            ];
        }

        if ($requests !== []) {
            $this->requestJson(
                'POST',
                '/spreadsheets/'.rawurlencode($spreadsheetId).':batchUpdate',
                ['requests' => $requests],
                $connection,
            );
        }
    }

    public function getValues(
        GoogleSheetsConnection $connection,
        string $spreadsheetId,
        string $range,
    ): array {
        $data = $this->requestJson(
            'GET',
            '/spreadsheets/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode($range).'?'.http_build_query([
                'valueRenderOption' => 'FORMULA',
                'majorDimension' => 'ROWS',
            ]),
            null,
            $connection,
        );

        return is_array($data['values'] ?? null) ? $data['values'] : [];
    }

    public function updateValues(
        GoogleSheetsConnection $connection,
        string $spreadsheetId,
        array $data,
    ): void {
        $this->requestJson(
            'POST',
            '/spreadsheets/'.rawurlencode($spreadsheetId).'/values:batchUpdate',
            [
                'valueInputOption' => 'RAW',
                'data' => $data,
            ],
            $connection,
        );
    }

    private function requestJson(
        string $method,
        string $path,
        ?array $payload,
        GoogleSheetsConnection $connection,
    ): array {
        $request = Http::withToken($this->accessToken($connection))
            ->acceptJson()
            ->timeout(30);
        $url = self::API_URL.$path;
        $response = $payload === null
            ? $request->send($method, $url)
            : $request->send($method, $url, ['json' => $payload]);

        $this->throwIfFailed($response);
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function accessToken(GoogleSheetsConnection $connection): string
    {
        if (
            $connection->access_token
            && $connection->token_expires_at
            && $connection->token_expires_at->isAfter(now()->addMinute())
        ) {
            return Crypt::decryptString($connection->access_token);
        }

        if (! $connection->refresh_token) {
            throw new GoogleSheetsException('Akun Google perlu dihubungkan kembali.', 401);
        }

        $tokens = $this->requestTokens([
            'grant_type' => 'refresh_token',
            'refresh_token' => Crypt::decryptString($connection->refresh_token),
        ]);
        $this->storeTokens($connection, $tokens);

        return Crypt::decryptString($connection->access_token);
    }

    private function requestTokens(array $credentials): array
    {
        $response = Http::asForm()
            ->acceptJson()
            ->timeout(30)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $this->requiredConfig('client_id'),
                'client_secret' => $this->requiredConfig('client_secret'),
                ...$credentials,
            ]);

        $this->throwIfFailed($response);
        $tokens = $response->json();
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            throw new GoogleSheetsException('Respons token Google tidak lengkap.');
        }

        return $tokens;
    }

    private function storeTokens(GoogleSheetsConnection $connection, array $tokens): void
    {
        $refreshToken = $tokens['refresh_token']
            ?? ($connection->refresh_token ? Crypt::decryptString($connection->refresh_token) : null);
        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new GoogleSheetsException('Google tidak memberikan refresh token. Cabut izin aplikasi di akun Google lalu hubungkan kembali.', 401);
        }

        $connection->forceFill([
            'access_token' => Crypt::encryptString($tokens['access_token']),
            'refresh_token' => Crypt::encryptString($refreshToken),
            'token_expires_at' => now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600))),
        ])->save();
    }

    private function requiredConfig(string $key): string
    {
        $value = config("services.google_sheets.{$key}");
        if (! is_string($value) || trim($value) === '') {
            throw new GoogleSheetsException("Konfigurasi Google OAuth {$key} belum diisi.", 503);
        }

        return $value;
    }

    private function throwIfFailed(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $message = $response->json('error.message')
            ?? $response->json('error_description')
            ?? $response->json('error');
        throw new GoogleSheetsException(
            is_string($message) && $message !== ''
                ? "Google API menolak permintaan ({$response->status()}): {$message}"
                : "Permintaan Google API gagal ({$response->status()}).",
            $response->status(),
        );
    }
}
