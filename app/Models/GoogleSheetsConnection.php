<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleSheetsConnection extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'oauth_state_expires_at' => 'datetime',
            'sync_lock_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }
}
