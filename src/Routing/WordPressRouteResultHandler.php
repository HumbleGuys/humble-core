<?php

namespace HumbleCore\Routing;

use Illuminate\Contracts\Support\Renderable;
use Stringable;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

class WordPressRouteResultHandler
{
    public function toResponse(mixed $result, ?int $status = null): Response
    {
        if ($result instanceof Response) {
            return $result;
        }

        if ($result instanceof Renderable || is_string($result) || $result instanceof Stringable) {
            $response = response($result);

            // A WordPress hook can set the HTTP status during view rendering.
            return $response->setStatusCode($status ?? (http_response_code() ?: 200));
        }

        throw new UnexpectedValueException('WordPress routes must return a response, renderable, or string.');
    }
}
