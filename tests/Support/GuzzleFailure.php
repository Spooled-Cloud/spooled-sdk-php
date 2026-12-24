<?php

declare(strict_types=1);

namespace Spooled\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Throwable;

/**
 * A failed transfer as the installed Guzzle reports it: 7 names the cURL error
 * number, 8 throws a class of its own for each kind.
 */
final class GuzzleFailure
{
    public static function withoutAnswer(string $message, Request $request, int $errno): Throwable
    {
        if (!class_exists(NetworkException::class)) {
            return new ConnectException($message, $request, null, ['errno' => $errno]);
        }

        return match ($errno) {
            28 => str_contains($message, 'Connection timeout')
                ? new ConnectTimeoutException($message, $request)
                : new NetworkTimeoutException($message, $request),
            52 => new NetworkException($message, $request),
            default => new ConnectException($message, $request),
        };
    }

    public static function answerCutOff(string $message, Request $request, int $errno): Throwable
    {
        return class_exists(ResponseTransferException::class)
            ? new ResponseTransferException($message, $request, new Response(200))
            : new RequestException($message, $request, new Response(200), null, ['errno' => $errno]);
    }
}
