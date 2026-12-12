<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use SoftDeletes;

    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id','username','email','name','password','picture','preferences','card','role','active'];
    protected $hidden = ['password','remember_token','deleted_at','created_at','updated_at'];
    protected $casts = ['password'=>'hashed', 'active'=>'boolean', 'preferences'=>'array', 'card'=>'encrypted:array'];

    public const DEFAULT_PREFERENCES = [
        'cuisine'=>'All', 'vegetarian'=>false, 'newsletter'=>false, 'reducedMotion'=>false, 'audio'=>false,
    ];

    public function profile(): array
    {
        return [...$this->toArray(), 'picture'=>$this->picture ?? ''];
    }
}
