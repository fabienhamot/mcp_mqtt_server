<?php

namespace App\Http\Controllers;

use App\Services\FontLibrary;
use Illuminate\Http\Response;

class DisplayFontController extends Controller
{
    public function __invoke(string $file, FontLibrary $fonts): Response
    {
        $font = $fonts->find($file) ?? abort(404);

        return response($font, 200, [
            'Content-Type' => 'font/'.pathinfo($file, PATHINFO_EXTENSION),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            // Le nom est l'empreinte du contenu : il ne change jamais
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
