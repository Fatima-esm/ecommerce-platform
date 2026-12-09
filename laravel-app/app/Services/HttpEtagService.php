<?php

namespace App\Services;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

class HttpEtagService
{
    public function respond(Request $request,mixed $data, bool $private = true): JsonResponse {

        $response = response()->json($data);

        $etag = hash('sha256', $response->getContent());

        $response->setEtag($etag);

        if ($private) {
            $response->setPrivate();
        }

        $response->headers->addCacheControlDirective('no-cache');

        $response->isNotModified($request);

        return $response;
    }
}
