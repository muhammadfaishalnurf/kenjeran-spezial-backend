<?php

namespace App\Services;

use App\Models\OneDriveConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MicrosoftGraphClient
{
    private const GRAPH_URL = 'https://graph.microsoft.com/v1.0';

    public function authorizationUrl(OneDriveConnection $connection): string
    {
        $state = Str::random(64);
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $connection->forceFill([
            'oauth_state_hash' => hash('sha256', $state),
            'oauth_state_expires_at' => now()->addMinutes(10),
            'oauth_code_verifier' => Crypt::encryptString($verifier),
        ])->save();

        return 'https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => $this->requiredConfig('client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->requiredConfig('redirect_uri'),
            'response_mode' => 'query',
            'scope' => 'offline_access Files.ReadWrite',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    public function exchangeAuthorizationCode(OneDriveConnection $connection, string $code): void
    {
        $verifier = Crypt::decryptString((string) $connection->oauth_code_verifier);
        $tokens = $this->requestTokens([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->requiredConfig('redirect_uri'),
            'code_verifier' => $verifier,
        ]);
        $this->storeTokens($connection, $tokens);
        $connection->forceFill([
            'oauth_state_hash' => null,
            'oauth_state_expires_at' => null,
            'oauth_code_verifier' => null,
        ])->save();

        $connection->forceFill([
            'account_name' => 'Akun Microsoft',
            'account_email' => null,
        ])->save();
    }

    public function clearTokens(OneDriveConnection $connection): void
    {
        $connection->forceFill([
            'account_name' => null,
            'account_email' => null,
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'drive_item_id' => null,
            'workbook_name' => null,
            'workbook_etag' => null,
            'oauth_state_hash' => null,
            'oauth_state_expires_at' => null,
            'oauth_code_verifier' => null,
            'last_status' => null,
            'last_message' => null,
            'last_synced_at' => null,
        ])->save();
    }

    public function listRootItems(OneDriveConnection $connection): array
    {
        $items = [];
        $url = self::GRAPH_URL.'/me/drive/root/children?$select=id,name,file,eTag&$top=100';

        while ($url !== null) {
            $page = $this->requestAbsoluteJson('GET', $url, null, $connection);
            foreach ($page['value'] ?? [] as $item) {
                if (isset($item['file']) && strtolower(pathinfo($item['name'] ?? '', PATHINFO_EXTENSION)) === 'xlsx') {
                    $items[] = [
                        'id' => $item['id'],
                        'name' => $item['name'],
                        'etag' => $item['eTag'] ?? null,
                    ];
                }
            }
            $url = $page['@odata.nextLink'] ?? null;
        }

        return $items;
    }

    public function getItem(OneDriveConnection $connection, string $itemId): array
    {
        return $this->requestJson(
            'GET',
            '/me/drive/items/'.rawurlencode($itemId).'?%24select=id,name,file,eTag',
            null,
            $connection,
        );
    }

    public function downloadItem(OneDriveConnection $connection, string $itemId): string
    {
        $token = $this->accessToken($connection);
        $response = Http::withToken($token)
            ->timeout(60)
            ->withOptions(['allow_redirects' => ['max' => 3]])
            ->get(self::GRAPH_URL.'/me/drive/items/'.rawurlencode($itemId).'/content');
        $this->throwIfFailed($response);

        return $response->body();
    }

    public function uploadItem(
        OneDriveConnection $connection,
        string $itemId,
        string $etag,
        string $contents,
    ): array {
        $session = $this->requestJson(
            'POST',
            '/me/drive/items/'.rawurlencode($itemId).'/createUploadSession',
            ['item' => ['@microsoft.graph.conflictBehavior' => 'replace']],
            $connection,
            ['If-Match' => $etag],
        );

        if (empty($session['uploadUrl'])) {
            throw new MicrosoftGraphException('Microsoft Graph tidak memberikan URL upload.');
        }

        $length = strlen($contents);
        $chunkSize = 10 * 1024 * 1024;
        $item = null;
        for ($offset = 0; $offset < $length; $offset += $chunkSize) {
            $chunk = substr($contents, $offset, $chunkSize);
            $end = $offset + strlen($chunk) - 1;
            $response = Http::timeout(60)
                ->withBody($chunk, 'application/octet-stream')
                ->withHeaders([
                    'Content-Length' => (string) strlen($chunk),
                    'Content-Range' => "bytes {$offset}-{$end}/{$length}",
                ])
                ->send('PUT', $session['uploadUrl']);

            $this->throwIfFailed($response);
            $uploadedItem = $response->json();
            if (is_array($uploadedItem) && ! empty($uploadedItem['id'])) {
                $item = $uploadedItem;
            }
        }

        if (! is_array($item) || empty($item['id'])) {
            throw new MicrosoftGraphException('Microsoft Graph belum menyelesaikan upload workbook.');
        }

        return $item;
    }

    private function requestJson(
        string $method,
        string $path,
        ?array $payload,
        OneDriveConnection $connection,
        array $headers = [],
    ): array {
        return $this->requestAbsoluteJson(
            $method,
            self::GRAPH_URL.$path,
            $payload,
            $connection,
            $headers,
        );
    }

    private function requestAbsoluteJson(
        string $method,
        string $url,
        ?array $payload,
        OneDriveConnection $connection,
        array $headers = [],
    ): array {
        $request = Http::withToken($this->accessToken($connection))
            ->acceptJson()
            ->timeout(30)
            ->withHeaders($headers);

        $response = $payload === null
            ? $request->send($method, $url)
            : $request->send($method, $url, ['json' => $payload]);

        $this->throwIfFailed($response);
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function accessToken(OneDriveConnection $connection): string
    {
        if (
            $connection->access_token
            && $connection->token_expires_at
            && $connection->token_expires_at->isAfter(now()->addMinute())
        ) {
            return Crypt::decryptString($connection->access_token);
        }

        if (! $connection->refresh_token) {
            throw new MicrosoftGraphException('OneDrive belum terhubung ulang. Hubungkan kembali akun Microsoft.');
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
            ->post('https://login.microsoftonline.com/consumers/oauth2/v2.0/token', [
                'client_id' => $this->requiredConfig('client_id'),
                'client_secret' => $this->requiredConfig('client_secret'),
                'scope' => 'offline_access Files.ReadWrite',
                ...$credentials,
            ]);

        $this->throwIfFailed($response);
        $tokens = $response->json();
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            throw new MicrosoftGraphException('Respons token Microsoft tidak lengkap.');
        }

        return $tokens;
    }

    private function storeTokens(OneDriveConnection $connection, array $tokens): void
    {
        $refreshToken = $tokens['refresh_token']
            ?? ($connection->refresh_token ? Crypt::decryptString($connection->refresh_token) : null);
        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new MicrosoftGraphException('Microsoft tidak mengembalikan refresh token. Hubungkan akun kembali.');
        }

        $connection->forceFill([
            'access_token' => Crypt::encryptString($tokens['access_token']),
            'refresh_token' => Crypt::encryptString($refreshToken),
            'token_expires_at' => now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600))),
        ])->save();
    }

    private function requiredConfig(string $key): string
    {
        $value = config("services.microsoft_graph.{$key}");
        if (! is_string($value) || trim($value) === '') {
            throw new MicrosoftGraphException("Konfigurasi Microsoft Graph {$key} belum diisi.");
        }

        return $value;
    }

    private function throwIfFailed(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        if ($response->status() === 412) {
            throw new MicrosoftGraphException('Workbook berubah saat sinkronisasi; perubahan Excel dipertahankan.', 412);
        }

        $message = $response->json('error.message') ?? $response->json('error_description');
        throw new MicrosoftGraphException(
            is_string($message) && $message !== ''
                ? "Microsoft Graph menolak permintaan ({$response->status()}): {$message}"
                : "Permintaan Microsoft Graph gagal ({$response->status()}).",
            $response->status(),
        );
    }
}
