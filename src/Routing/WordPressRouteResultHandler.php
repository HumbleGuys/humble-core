<?php

namespace HumbleCore\Routing;

use Illuminate\Contracts\Support\Renderable;
use Stringable;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

class WordPressRouteResultHandler
{
    public function toResponse(mixed $result, int $status = 200): Response
    {
        if ($result instanceof Response) {
            return $result;
        }

        if ($result instanceof Renderable || is_string($result) || $result instanceof Stringable) {
            return response($result, $status);
        }

        throw new UnexpectedValueException('WordPress routes must return a response, renderable, or string.');
    }
}
