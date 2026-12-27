<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Browser;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** A one-shot browser scenario. Each run starts an isolated Chromium context. */
final class Browser
{
    /** @var list<array{string, string, string}> */
    private array $steps = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly int $stepTimeoutMs = 5_000,
        private readonly int $runTimeoutMs = 60_000,
        private readonly string $node = 'node',
        private readonly ?string $nodeProject = null,
    ) {
        $parts = parse_url($baseUrl);
        if ($parts === false || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || empty($parts['host']) || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment'])) !== []
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new InvalidArgumentException('Browser base URL must be an HTTP(S) origin.');
        }
        if ($stepTimeoutMs < 1 || $runTimeoutMs < $stepTimeoutMs || $runTimeoutMs > 300_000) {
            throw new InvalidArgumentException('Browser timeout budget is invalid.');
        }
    }

    public function visit(string $path): self
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($path, '\\') || preg_match('/[\x00-\x20\x7f]/', $path)) {
            throw new InvalidArgumentException('Browser visits require a root-relative path.');
        }
        return $this->add('visit', $path);
    }

    public function click(string $selector): self
    {
        return $this->add('click', $selector);
    }

    public function fill(string $selector, #[\SensitiveParameter] string $value): self
    {
        return $this->add('fill', $selector, $value);
    }

    public function assertSee(string $text): self
    {
        return $this->add('see', $text);
    }

    public function waitForVisible(string $selector): self
    {
        return $this->add('visible', $selector);
    }

    public function run(): void
    {
        if ($this->steps === []) {
            throw new InvalidArgumentException('A browser scenario must contain at least one step.');
        }
        $steps = $this->steps;
        $this->steps = [];
        $payload = json_encode([
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->stepTimeoutMs,
            'steps' => $steps,
        ], JSON_THROW_ON_ERROR);
        if (strlen($payload) > 262_144) {
            throw new InvalidArgumentException('Browser scenario exceeds the input limit.');
        }
        $project = realpath($this->nodeProject ?? (getcwd() ?: '.'));
        if ($project === false || !is_dir($project)) {
            throw new InvalidArgumentException('The Node project directory does not exist.');
        }
        $result = $this->execute($payload, $project);
        if ($result === 'ok') {
            Assert::assertTrue(true);
            return;
        }
        if (preg_match('/\Astep:(\d+)\z/', $result, $match) && isset($steps[(int) $match[1]])) {
            $index = (int) $match[1];
            Assert::fail(sprintf('Browser step %d (%s) failed or timed out.', $index + 1, $steps[$index][0]));
        }
        throw new RuntimeException(match ($result) {
            'dependency' => 'Playwright could not be loaded from the Node project.',
            'launch' => 'Chromium could not launch. Run npx playwright install chromium.',
            default => 'Browser runner exited without a valid result.',
        });
    }

    private function add(string $action, string $argument, string $value = ''): self
    {
        if ($argument === '' || count($this->steps) >= 100) {
            throw new InvalidArgumentException('Browser step is empty or exceeds the scenario limit.');
        }
        $this->steps[] = [$action, $argument, $value];
        return $this;
    }

    private function execute(#[\SensitiveParameter] string $payload, string $project): string
    {
        $input = tmpfile();
        $output = tmpfile();
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('Could not allocate browser runner streams.');
        }
        try {
            if (fwrite($input, $payload) !== strlen($payload) || !rewind($input)) {
                throw new RuntimeException('Could not write browser scenario.');
            }
            $process = @proc_open(
                [$this->node, '--unhandled-rejections=strict', __DIR__ . '/runner.cjs'],
                [$input, $output, ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                $pipes,
                $project,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start the Node browser runner.');
            }
            $deadline = hrtime(true) + $this->runTimeoutMs * 1_000_000;
            try {
                while (proc_get_status($process)['running']) {
                    if (hrtime(true) >= $deadline) {
                        proc_terminate($process);
                        $grace = hrtime(true) + 500_000_000;
                        while (proc_get_status($process)['running'] && hrtime(true) < $grace) {
                            usleep(10_000);
                        }
                        if (proc_get_status($process)['running']) {
                            proc_terminate($process, 9);
                        }
                        throw new RuntimeException('Browser scenario exceeded its total timeout.');
                    }
                    usleep(10_000);
                }
                rewind($output);
                return trim((string) fread($output, 64));
            } finally {
                proc_close($process);
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }
}
