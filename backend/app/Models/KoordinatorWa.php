<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['kelompok_id', 'no_hp', 'nama'])]
class KoordinatorWa extends Model
{
    protected $table = 'koordinator_was';
}
