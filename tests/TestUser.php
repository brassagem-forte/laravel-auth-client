<?php

namespace BrassagemForte\AuthClient\Tests;

use Illuminate\Foundation\Auth\User as Authenticatable;

class TestUser extends Authenticatable
{
    protected $table  = 'users';
    protected $guarded = [];
}
