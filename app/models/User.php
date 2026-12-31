<?php

namespace App\Models;

use App\Core\HasApiTokens;
use App\Core\HasAuthorization;
use App\Core\Model;

class User extends Model
{
    use HasApiTokens, HasAuthorization;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
    ];
}
