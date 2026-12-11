<?php

namespace Promethys\Revive\Tests\Fixtures\Models;

use Workbench\App\Models\Post;

class PostWithBootedHook extends Post
{
    protected $table = 'posts';

    public static bool $bootedHookRan = false;

    protected static function booted(): void
    {
        static::$bootedHookRan = true;
    }
}
