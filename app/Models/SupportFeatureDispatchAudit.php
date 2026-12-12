<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una intención durable de avisar a Lucas por cada funcionalidad despachada por Martín. */
class SupportFeatureDispatchAudit extends Model
{
    protected $guarded = [];
    protected $casts = ['sent_at' => 'datetime'];
}
