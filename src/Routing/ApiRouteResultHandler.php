<?php

namespace HumbleCore\Routing;

use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

class ApiRouteResultHandler
{
    public function toResponse(mixed $result): Response
    {
        if ($result === null) {
            throw new UnexpectedValueException('API route actions must return a response value.');
        }

        return $result instanceof Response ? $result : response($result);
    }
}
