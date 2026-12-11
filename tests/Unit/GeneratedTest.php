<?php

declare(strict_types=1);

namespace GetStream\Agents\Tests\Unit;

use GetStream\Agents\Generated\ImageSource;
use GetStream\Agents\Generated\RespondRequest;
use GetStream\Agents\Tests\Support\LocalRouter;
use PHPUnit\Framework\TestCase;

final class GeneratedTest extends TestCase
{
    public function testAPropertyAddedToTheSpecKeepsTheReleasedPositionalArguments(): void
    {
        // images came after request_id; alphabetically it would have taken request_id's place.
        $request = new RespondRequest('question', null, 'device-1', 'request-1');
        $withPhoto = new RespondRequest('question', null, 'device-1', 'request-1', [new ImageSource(url: 'data:image/png;base64,AA==')]);

        self::assertSame(['text' => 'question', 'client_id' => 'device-1', 'request_id' => 'request-1'], $request->toArray());
        self::assertSame('request-1', $withPhoto->requestId);
        self::assertSame([['url' => 'data:image/png;base64,AA==']], $withPhoto->toArray()['images']);
    }

    public function testGeneratorReadsHttpUrlAndFailsOnHttpError(): void
    {
        $yaml = file_get_contents(__DIR__ . '/../../api/openapi.yaml');
        self::assertIsString($yaml);

        $router = new LocalRouter();
        try {
            $router->answerRaw('GET', '/openapi.yaml', 200, $yaml, ['Content-Type' => 'application/yaml']);
            $router->answerRaw('GET', '/missing.yaml', 404, 'not found');

            [$code, $stdout, $stderr] = $this->runGenerator([$router->url . '/openapi.yaml', '--check']);
            self::assertSame(0, $code, $stderr);
            self::assertStringContainsString('src/Generated is up to date', $stdout);

            [$errCode, , $errStderr] = $this->runGenerator([$router->url . '/missing.yaml', '--check']);
            self::assertSame(1, $errCode);
            self::assertStringContainsString('HTTP 404', $errStderr);
        } finally {
            $router->stop();
        }
    }

    public function testGeneratorReadsLocalFileAndRefusesUnsupportedSchemes(): void
    {
        [$code, $stdout, $stderr] = $this->runGenerator([__DIR__ . '/../../api/openapi.yaml', '--check']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('src/Generated is up to date', $stdout);

        [$schemeCode, , $schemeStderr] = $this->runGenerator(['ftp://example.com/openapi.yaml', '--check']);
        self::assertSame(2, $schemeCode);
        self::assertStringContainsString('unsupported URL scheme', $schemeStderr);

        [$missingCode, , $missingStderr] = $this->runGenerator(['/nonexistent/openapi.yaml', '--check']);
        self::assertSame(2, $missingCode);
        self::assertStringContainsString('spec file not found', $missingStderr);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} [exit code, stdout, stderr]
     */
    private function runGenerator(array $args): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/generate.php', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [$code, $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
    }
}
