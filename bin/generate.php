<?php

declare(strict_types=1);

/*
 * Generates src/Generated from the router's OpenAPI spec: one final readonly class per object
 * schema and one backed enum per enum schema. Operations are not generated; the request layer in
 * Client is hand-written.
 *
 *     php bin/generate.php                        fetches latest spec from GetStream/Agents, updates api/openapi.yaml, writes src/Generated
 *     php bin/generate.php https://.../spec.yaml  fetches spec from URL, updates api/openapi.yaml, writes src/Generated
 *     php bin/generate.php path/to/openapi.yaml   reads local file, updates api/openapi.yaml (if different), writes src/Generated
 *     php bin/generate.php [source] --check       fails if src/Generated is out of step (defaults to api/openapi.yaml; never writes files)
 */

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

const DEFAULT_SPEC_URL = 'https://raw.githubusercontent.com/GetStream/Agents/main/acceleration/api/openapi.yaml';
const LOCAL_SPEC = __DIR__ . '/../api/openapi.yaml';
const TARGET = __DIR__ . '/../src/Generated';
const NS = 'GetStream\\Agents\\Generated';

/** @var list<string> $argv */
$argv = $_SERVER['argv'];
$args = array_slice($argv, 1);
$check = false;
$source = null;
foreach ($args as $arg) {
    if ($arg === '-h' || $arg === '--help') {
        fwrite(STDOUT, usage());
        exit(0);
    }
    if ($arg === '--check') {
        $check = true;
        continue;
    }
    if (str_starts_with($arg, '-')) {
        fwrite(STDERR, "unknown option: {$arg}\n" . usage());
        exit(2);
    }
    if ($source !== null) {
        fwrite(STDERR, "unexpected extra argument: {$arg}\n" . usage());
        exit(2);
    }
    $source = $arg;
}

if ($source === null) {
    $source = $check ? LOCAL_SPEC : DEFAULT_SPEC_URL;
}

[$yaml, $fromRemote] = loadSpec($source);
$schemas = parseSchemas($yaml, $source);

$files = [];
foreach ($schemas as $name => $schema) {
    if (isset($schema['enum'])) {
        $files[$name . '.php'] = enumOf($name, $schema);
    } elseif (($schema['type'] ?? null) === 'object' && isset($schema['properties'])) {
        foreach (classOf($name, $schema, $schemas) as $class => $code) {
            $files[$class . '.php'] = $code;
        }
    }
}
ksort($files);

if ($check) {
    $stale = [];
    foreach ($files as $file => $code) {
        if (@file_get_contents(TARGET . '/' . $file) !== $code) {
            $stale[] = $file;
        }
    }
    foreach (existing() as $existing) {
        if (!isset($files[basename($existing)])) {
            $stale[] = basename($existing);
        }
    }
    if ($stale !== []) {
        fwrite(STDERR, "src/Generated is stale; run composer generate:\n  " . implode("\n  ", $stale) . "\n");
        exit(1);
    }
    echo 'src/Generated is up to date (' . count($files) . " files)\n";
    exit(0);
}

$shouldWriteSpec = $fromRemote || !sameFile($source, LOCAL_SPEC);
if ($shouldWriteSpec) {
    $specDir = dirname(LOCAL_SPEC);
    if (!is_dir($specDir)) {
        mkdir($specDir, 0o755, true);
    }
    if (file_put_contents(LOCAL_SPEC, $yaml) === false) {
        fwrite(STDERR, 'failed to write ' . LOCAL_SPEC . "\n");
        exit(1);
    }
    echo "updated api/openapi.yaml from {$source}\n";
}

if (!is_dir(TARGET)) {
    mkdir(TARGET, 0o755, true);
}
foreach (existing() as $existing) {
    unlink($existing);
}
foreach ($files as $file => $code) {
    file_put_contents(TARGET . '/' . $file, $code);
}
echo 'wrote ' . count($files) . " files to src/Generated\n";

function usage(): string
{
    return "usage: php bin/generate.php [url|path/to/openapi.yaml] [--check]\n"
        . '  default source: ' . DEFAULT_SPEC_URL . " (or api/openapi.yaml with --check)\n";
}

/**
 * Loads the raw YAML text from an HTTP/HTTPS URL or local file path.
 *
 * @return array{0: string, 1: bool} [yaml content, true when fetched over HTTP(S)]
 */
function loadSpec(string $source): array
{
    if (preg_match('#^https?://#i', $source) === 1) {
        return [fetchUrl($source), true];
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $source) === 1) {
        fwrite(STDERR, "unsupported URL scheme (only http:// and https:// are allowed): {$source}\n");
        exit(2);
    }
    if (!is_file($source)) {
        fwrite(STDERR, "spec file not found: {$source}\n" . usage());
        exit(2);
    }
    $yaml = file_get_contents($source);
    if ($yaml === false) {
        fwrite(STDERR, "failed to read spec file: {$source}\n");
        exit(1);
    }
    return [$yaml, false];
}

function fetchUrl(string $url): string
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 30,
            'max_redirects' => 5,
            'ignore_errors' => true,
            'header' => "User-Agent: getstream-stream-agents-php-generator\r\nAccept: application/yaml, text/yaml, text/plain, */*\r\n",
        ],
    ]);
    $stream = @fopen($url, 'rb', false, $context);
    if ($stream === false) {
        $error = error_get_last()['message'] ?? 'connection failed';
        fwrite(STDERR, "failed to fetch {$url}: {$error}\n");
        exit(1);
    }
    try {
        $meta = stream_get_meta_data($stream);
        $body = stream_get_contents($stream);
    } finally {
        fclose($stream);
    }
    $status = httpStatus($meta['wrapper_data'] ?? null);
    if ($status < 200 || $status >= 300) {
        fwrite(STDERR, "failed to fetch {$url}: HTTP {$status}\n");
        exit(1);
    }
    if ($body === false || $body === '') {
        fwrite(STDERR, "empty response from {$url}\n");
        exit(1);
    }
    return $body;
}

function httpStatus(mixed $headers): int
{
    if (!is_array($headers)) {
        return 0;
    }
    $status = 0;
    foreach ($headers as $line) {
        if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})\b#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    return $status;
}

/**
 * @return array<string, array<string, mixed>>
 */
function parseSchemas(string $yaml, string $source): array
{
    try {
        $document = Yaml::parse($yaml);
    } catch (ParseException $e) {
        fwrite(STDERR, "invalid YAML in {$source}: {$e->getMessage()}\n");
        exit(1);
    }
    if (!is_array($document) || !isset($document['components']) || !is_array($document['components']) || !isset($document['components']['schemas']) || !is_array($document['components']['schemas'])) {
        fwrite(STDERR, "spec {$source} has no components.schemas\n");
        exit(1);
    }
    $schemas = [];
    foreach ($document['components']['schemas'] as $name => $schema) {
        if (is_string($name) && is_array($schema)) {
            /** @var array<string, mixed> $schema */
            $schemas[$name] = $schema;
        }
    }
    if ($schemas === []) {
        fwrite(STDERR, "spec {$source} has no schemas under components.schemas\n");
        exit(1);
    }
    return $schemas;
}

function sameFile(string $a, string $b): bool
{
    $realA = realpath($a);
    $realB = realpath($b);
    return $realA !== false && $realB !== false && $realA === $realB;
}

/**
 * @param array<string, mixed> $schema
 */
function enumOf(string $name, array $schema): string
{
    $cases = '';
    foreach (lst($schema['enum']) as $value) {
        $value = str($value);
        $cases .= '    case ' . caseName($value) . ' = ' . var_export($value, true) . ";\n";
    }
    return fileHeader() . docblock(str($schema['description'] ?? ''), '') . "enum {$name}: string\n{\n{$cases}}\n";
}

/**
 * @param array<string, mixed> $schema
 * @param array<string, array<string, mixed>> $schemas
 * @return array<string, string>
 */
function classOf(string $name, array $schema, array $schemas): array
{
    $out = [];
    $required = lst($schema['required'] ?? []);
    $fields = [];
    foreach (arr($schema['properties']) as $wire => $property) {
        $field = fieldOf($name, $wire, arr($property), $schemas, $out);
        $field['required'] = in_array($wire, $required, true);
        $fields[] = $field;
    }
    // Required parameters come first so a caller can pass them positionally, and a parameter the
    // class already had keeps its place: the spec lists properties alphabetically, so a new one
    // would otherwise shift those after it and a positional call written against an earlier
    // release would pass its arguments to the wrong parameters. New ones follow, in spec order
    // (usort is stable).
    $released = array_flip(releasedParameters($name));
    $place = static fn (array $field): int => $released[str($field['php'])] ?? PHP_INT_MAX;
    usort($fields, static fn (array $a, array $b): int => [$b['required'], $place($a)] <=> [$a['required'], $place($b)]);

    $params = [];
    $hydrate = [];
    $serialize = [];
    foreach ($fields as $field) {
        $doc = $field['doc'] !== $field['type'] ? "        /** @var {$field['doc']}" . ($field['required'] ? '' : '|null') . " */\n" : '';
        $description = $field['description'] !== '' ? '        // ' . oneLine($field['description']) . "\n" : '';
        $params[] = $description . $doc . '        public ' . ($field['required'] ? $field['type'] : nullable($field['type']))
            . ' $' . $field['php'] . ($field['required'] ? '' : ' = null');
        $read = sprintf($field['read'], var_export($field['wire'], true));
        $hydrate[] = '            ' . $field['php'] . ': ' . ($field['required'] || $field['type'] === 'mixed' ? $read : 'array_key_exists(' . var_export($field['wire'], true) . ', $data) && $data[' . var_export($field['wire'], true) . "] !== null ? {$read} : null");
        $value = '$this->' . $field['php'];
        $serialize[] = $field['required']
            ? '        $out[' . var_export($field['wire'], true) . '] = ' . sprintf($field['write'], $value) . ";\n"
            : "        if ({$value} !== null) {\n            \$out[" . var_export($field['wire'], true) . '] = ' . sprintf($field['write'], $value) . ";\n        }\n";
    }

    $source = fileHeader()
        . "use GetStream\\Agents\\Json;\n\n"
        . docblock(str($schema['description'] ?? ''), '')
        . "final readonly class {$name}\n{\n"
        . "    public function __construct(\n" . implode(",\n", $params) . ",\n    ) {\n    }\n\n"
        . "    /**\n     * @param array<mixed> \$data\n     */\n"
        . "    public static function fromArray(array \$data): self\n    {\n        return new self(\n" . implode(",\n", $hydrate) . ",\n        );\n    }\n\n"
        . "    /**\n     * The request body, leaving out every field that was not set.\n     *\n     * @return array<string, mixed>\n     */\n"
        . "    public function toArray(): array\n    {\n        \$out = [];\n" . implode('', $serialize) . "        return \$out;\n    }\n}\n";
    $out[$name] = $source;
    return $out;
}

/**
 * The constructor parameters of the class as committed in src/Generated, in order: the positions
 * callers already use. Empty for a class not generated before.
 *
 * @return list<string>
 */
function releasedParameters(string $class): array
{
    $source = @file_get_contents(TARGET . '/' . $class . '.php');
    if ($source === false || preg_match('/public function __construct\((.*?)\n    \) \{/s', $source, $constructor) !== 1) {
        return [];
    }
    preg_match_all('/^        public [^$\n]*\$(\w+)/m', $constructor[1], $parameters);
    return $parameters[1];
}

/**
 * How one property is typed, read off the wire and written back to it.
 *
 * @param array<string, mixed> $property
 * @param array<string, array<string, mixed>> $schemas
 * @param array<string, string> $out nested classes an inline object needs
 * @return array{wire: string, php: string, type: string, doc: string, read: string, write: string, description: string}
 */
function fieldOf(string $owner, string $wire, array $property, array $schemas, array &$out): array
{
    $typed = typeOf($owner, $wire, $property, $schemas, $out);
    return [
        'wire' => $wire,
        'php' => camel($wire),
        'type' => $typed[0],
        'doc' => $typed[1],
        'read' => $typed[2],
        'write' => $typed[3],
        'description' => str($property['description'] ?? ''),
    ];
}

/**
 * @param array<string, mixed> $property
 * @param array<string, array<string, mixed>> $schemas
 * @param array<string, string> $out
 * @return array{0: string, 1: string, 2: string, 3: string} php type, phpdoc type, read with %s as the key, write with %s as the value
 */
function typeOf(string $owner, string $wire, array $property, array $schemas, array &$out): array
{
    if (isset($property['$ref'])) {
        $ref = substr(str($property['$ref']), strlen('#/components/schemas/'));
        $target = $schemas[$ref];
        if (isset($target['enum'])) {
            // The enum when the value is one this SDK knows, the string when the router has
            // learnt a new one since.
            return [$ref . '|string', $ref . '|string', "Json::enum(\$data, %s, {$ref}::class)", 'Json::enumValue(%s)'];
        }
        if (($target['type'] ?? null) === 'object' && isset($target['properties'])) {
            return [$ref, $ref, "{$ref}::fromArray(Json::object(\$data, %s))", '%s->toArray()'];
        }
        return ['mixed', 'mixed', '$data[%s] ?? null', '%s'];
    }

    $type = $property['type'] ?? null;
    if (isset($property['enum']) && $type !== 'integer' && $type !== 'number') {
        return ['string', 'string', 'Json::string($data, %s)', '%s'];
    }
    switch ($type) {
        case 'string':
            if (($property['format'] ?? '') === 'date-time') {
                return ['\\DateTimeImmutable', '\\DateTimeImmutable', 'Json::date($data, %s)', 'Json::dateValue(%s)'];
            }
            return ['string', 'string', 'Json::string($data, %s)', '%s'];
        case 'integer':
            return ['int', 'int', 'Json::int($data, %s)', '%s'];
        case 'number':
            return ['float', 'float', 'Json::float($data, %s)', '%s'];
        case 'boolean':
            return ['bool', 'bool', 'Json::bool($data, %s)', '%s'];
        case 'array':
            $items = arr($property['items'] ?? []);
            if (isset($items['$ref'])) {
                $ref = substr(str($items['$ref']), strlen('#/components/schemas/'));
                $target = $schemas[$ref];
                if (isset($target['enum'])) {
                    return ['array', "list<{$ref}|string>", "Json::enums(\$data, %s, {$ref}::class)", 'Json::enumValues(%s)'];
                }
                if (($target['type'] ?? null) === 'object' && isset($target['properties'])) {
                    return ['array', "list<{$ref}>", "array_map({$ref}::fromArray(...), Json::objects(\$data, %s))", 'array_map(static fn (' . $ref . ' $each): array => $each->toArray(), %s)'];
                }
                return ['array', 'list<mixed>', 'Json::list($data, %s)', '%s'];
            }
            if (isset($items['properties'])) {
                $nested = $owner . pascal($wire) . 'Item';
                foreach (classOf($nested, $items, $schemas) as $class => $source) {
                    $out[$class] = $source;
                }
                return ['array', "list<{$nested}>", "array_map({$nested}::fromArray(...), Json::objects(\$data, %s))", 'array_map(static fn (' . $nested . ' $each): array => $each->toArray(), %s)'];
            }
            return match ($items['type'] ?? null) {
                'string' => ['array', 'list<string>', 'Json::strings($data, %s)', '%s'],
                'integer' => ['array', 'list<int>', 'Json::ints($data, %s)', '%s'],
                'object' => ['array', 'list<array<string, mixed>>', 'Json::objects($data, %s)', '%s'],
                default => ['array', 'list<mixed>', 'Json::list($data, %s)', '%s'],
            };
        case 'object':
            if (isset($property['properties'])) {
                $nested = $owner . pascal($wire);
                foreach (classOf($nested, $property, $schemas) as $class => $source) {
                    $out[$class] = $source;
                }
                return [$nested, $nested, "{$nested}::fromArray(Json::object(\$data, %s))", '%s->toArray()'];
            }
            $values = $property['additionalProperties'] ?? true;
            if (is_array($values) && ($values['type'] ?? null) === 'string') {
                return ['array', 'array<string, string>', 'Json::stringMap($data, %s)', '%s'];
            }
            return ['array', 'array<string, mixed>', 'Json::object($data, %s)', 'Json::objectValue(%s)'];
    }
    return ['mixed', 'mixed', '$data[%s] ?? null', '%s'];
}

function nullable(string $type): string
{
    if ($type === 'mixed') {
        return 'mixed';
    }
    return str_contains($type, '|') ? $type . '|null' : '?' . $type;
}

function fileHeader(): string
{
    return "<?php\n\n// Generated by bin/generate.php from acceleration/api/openapi.yaml. Do not edit.\n\ndeclare(strict_types=1);\n\nnamespace " . NS . ";\n\n";
}

function docblock(string $text, string $indent): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $lines = explode("\n", wordwrap(str_replace('*/', '* /', preg_replace('/\s+/', ' ', $text) ?? $text), 92));
    return $indent . "/**\n" . implode('', array_map(static fn (string $line): string => $indent . ' * ' . rtrim($line) . "\n", $lines)) . $indent . " */\n";
}

function oneLine(string $text): string
{
    $flat = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    return strlen($flat) > 110 ? rtrim(substr($flat, 0, 107)) . '...' : $flat;
}

function camel(string $wire): string
{
    $pascal = pascal($wire);
    return strtolower($pascal[0]) . substr($pascal, 1);
}

function pascal(string $wire): string
{
    return str_replace(' ', '', ucwords(str_replace(['_', '-', '.', '$'], ' ', $wire)));
}

function caseName(string $value): string
{
    if ($value === '') {
        return 'None';
    }
    $name = pascal(preg_replace('/[^A-Za-z0-9]+/', '_', $value) ?? $value);
    return ctype_digit($name[0]) ? 'V' . $name : $name;
}

/**
 * @return list<string>
 */
function existing(): array
{
    $found = glob(TARGET . '/*.php');
    return $found === false ? [] : $found;
}

function str(mixed $value): string
{
    return is_scalar($value) ? (string) $value : '';
}

/**
 * @return array<string, mixed>
 */
function arr(mixed $value): array
{
    if (!is_array($value)) {
        return [];
    }
    /** @var array<string, mixed> $value */
    return $value;
}

/**
 * @return list<mixed>
 */
function lst(mixed $value): array
{
    return is_array($value) ? array_values($value) : [];
}
