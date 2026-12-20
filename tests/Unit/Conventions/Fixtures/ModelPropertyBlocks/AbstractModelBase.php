<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Illuminate\Database\Eloquent\Model;

abstract class AbstractModelBase extends Model
{
    protected $table = 'permissions';
}
