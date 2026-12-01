<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MensajeChat extends Model
{
    protected $table = 'mensajes_chat';

    protected $fillable = [
        'user_id',
        'emisor',
        'mensaje',
    ];

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}