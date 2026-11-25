<?php

namespace Lanyard\Tests;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * A real endpoint on a port of this machine, for what fakes never reach:
 * curl's options, and how much of an answer it reads and inflates.
 */
trait AnswersOverTheWire
{
    /**
     * A process of its own that reads one request and answers it with these
     * bytes, as they are.
     *
     * @return array{resource, int} the process and its port
     */
    protected function answeringOnce(string $raw): array
    {
        $server = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
            $answer = stream_get_contents(STDIN);
            $client = stream_socket_accept($server, 10);
            stream_set_timeout($client, 10);
            $request = '';
            while (! str_contains($request, "\r\n\r\n") && ! feof($client)) {
                $request .= fread($client, 8192);
            }
            [$head, $body] = explode("\r\n\r\n", $request, 2) + ['', ''];
            $length = preg_match('/^content-length: *(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
            while (strlen($body) < $length && ! feof($client)) {
                $body .= fread($client, 8192);
            }
            @fwrite($client, $answer);
            fclose($client);
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $server], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $port = (int) fgets($pipes[1]);
        fwrite($pipes[0], $raw);
        fclose($pipes[0]);

        return [$process, $port];
    }

    /** A raw HTTP/1.1 answer with this status line, body and extra headers. */
    protected static function rawAnswer(string $status, string $body, string $headers = ''): string
    {
        return "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\n{$headers}Content-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}";
    }

    /** As rawAnswer(), with no Content-Length: the body comes in 1 KB chunks, so its size is never announced. */
    protected static function chunkedAnswer(string $status, string $body): string
    {
        $chunks = implode('', array_map(fn (string $chunk) => dechex(strlen($chunk))."\r\n{$chunk}\r\n", str_split($body, 1024)));

        return "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n{$chunks}0\r\n\r\n";
    }

    /**
     * Stray requests allowed, and the size of every answer's body as it was
     * buffered recorded in $sizes from now on (an answer whose read curl
     * stopped is never built, so it adds none).
     *
     * @param  list<int|null>  $sizes
     */
    protected function recordBufferedSizes(array &$sizes): void
    {
        Http::allowStrayRequests();
        Http::globalResponseMiddleware(function (ResponseInterface $response) use (&$sizes): ResponseInterface {
            $sizes[] = $response->getBody()->getSize();

            return $response;
        });
    }
}
