<?php

namespace App\Http\Controllers;

use App\Services\DisplayImageStore;
use Illuminate\Http\Response;

class DisplayImageController extends Controller
{
    public function __invoke(string $name, DisplayImageStore $images): Response
    {
        $image = $images->find($name) ?? abort(404);

        return response($image, 200, [
            'Content-Type' => 'image/'.pathinfo($name, PATHINFO_EXTENSION),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
