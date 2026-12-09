<?php

declare(strict_types=1);

namespace Acme\Kit\Http;

use Symfony\Component\HttpFoundation\Response;

abstract class BaseController
{
    public const REPOSITORY_NAME = '';

    /** @var mixed Set from REPOSITORY_NAME by the constructor (untyped, like many framework base controllers). */
    protected $repository;

    public function __construct()
    {
        if (static::REPOSITORY_NAME) {
            $this->repository = repo(static::REPOSITORY_NAME);
        }
    }

    protected function success($data = [])
    {
        return $this->send($data, Response::HTTP_OK);
    }

    protected function notFound($data = null)
    {
        return $this->send($data, Response::HTTP_NOT_FOUND);
    }

    /** Despite its name it answers 200: a guard that returns this does not deny anything. */
    protected function missing($data = null)
    {
        return $this->send($data, Response::HTTP_OK);
    }

    /** Not only denials: one path returns something else, so a guard using it is not a plain denial. */
    protected function quietDeny($data = null)
    {
        if ($data === null) {
            return $this->send([], Response::HTTP_NOT_FOUND);
        }

        return $data;
    }

    protected function send($data, int $status)
    {
        return response()->json($data, $status);
    }
}
