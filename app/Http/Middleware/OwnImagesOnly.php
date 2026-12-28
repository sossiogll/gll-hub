<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page of the panel loads no image from an address written in a text. The editor shows the images of a text as soon as
 * the page opens, and the text can come from a program: whoever chose the address would know that it was read, and from where.
 */
final class OwnImagesOnly
{
    /** `blob:` are the previews of the files being uploaded; the other host draws the avatars of Filament. */
    private const string POLICY = "img-src 'self' data: blob: https://ui-avatars.com";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', self::POLICY);

        return $response;
    }
}
