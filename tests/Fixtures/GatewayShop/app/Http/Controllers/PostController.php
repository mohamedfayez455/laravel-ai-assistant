<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Models\Post;

class PostController extends Controller
{
    // Route key binding `{post:slug}`; ownership via policy.
    public function show(Post $post)
    {
        $this->authorize('view', $post);

        return response()->json($post);
    }
}
