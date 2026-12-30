<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        ApiException::class,
    ];

    /**
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (ApiException $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            return $this->errorResponse($request, $e->getMessage(), $e->errorCode, $e->status, $e->details);
        });

        $this->renderable(function (ValidationException $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            return $this->errorResponse($request, $e->getMessage(), 'VALIDATION_ERROR', 422, $e->errors());
        });

        $this->renderable(function (AuthenticationException $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            return $this->errorResponse($request, 'Unauthenticated. A valid bearer token is required.', 'UNAUTHENTICATED', 401);
        });

        $this->renderable(function (ThrottleRequestsException $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            return $this->errorResponse(
                $request,
                'Too many requests. Please slow down and try again shortly.',
                'TOO_MANY_REQUESTS',
                429,
                [],
                $e->getHeaders()
            );
        });

        $this->renderable(function (HttpExceptionInterface $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            return $this->renderHttpExceptionResponse($request, $e);
        });

        $this->renderable(function (Throwable $e, Request $request) {
            if (! $this->wantsJson($request)) {
                return null;
            }

            $details = [];
            if (config('app.debug')) {
                $details = [
                    'exception' => get_class($e),
                    'file' => basename($e->getFile()).':'.$e->getLine(),
                ];
            }

            return $this->errorResponse(
                $request,
                config('app.debug') ? $e->getMessage() : 'An unexpected server error occurred.',
                'SERVER_ERROR',
                500,
                $details
            );
        });
    }

    protected function wantsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson() || $request->isJson();
    }

    protected function renderHttpExceptionResponse(Request $request, HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();

        if ($e->getPrevious() instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->errorResponse($request, 'Resource not found.', 'NOT_FOUND', 404);
        }

        $code = $this->codeForStatus($status);

        $message = $e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$status] ?? 'Error');

        if ($status === 404) {
            $message = 'Resource not found.';
        } elseif ($status === 403 && $message === 'This action is unauthorized.') {
            $message = 'You are not authorized to perform this action.';
        }

        return $this->errorResponse($request, $message, $code, $status, [], $e->getHeaders());
    }

    protected function codeForStatus(int $status): string
    {
        $map = [
            400 => 'BAD_REQUEST',
            401 => 'UNAUTHENTICATED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            405 => 'METHOD_NOT_ALLOWED',
            409 => 'CONFLICT',
            422 => 'UNPROCESSABLE_ENTITY',
            429 => 'TOO_MANY_REQUESTS',
        ];

        return $map[$status] ?? ($status >= 500 ? 'SERVER_ERROR' : 'HTTP_ERROR');
    }

    protected function errorResponse(
        Request $request,
        string $message,
        string $code,
        int $status,
        array $details = [],
        array $headers = []
    ): JsonResponse {
        $payload = [
            'success' => false,
            'message' => $message,
            'error' => [
                'code' => $code,
                'details' => empty($details) ? new \stdClass() : $details,
            ],
        ];

        return response()->json($payload, $status, $headers);
    }
}
