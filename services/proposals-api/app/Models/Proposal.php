<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Proposal extends Model
{
    protected $fillable = [
        'customer_name',
        'customer_document',
        'amount_cents',
        'term_months',
    ];
}
