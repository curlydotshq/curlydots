<?php

use Illuminate\Support\Facades\File;

test('openapi spec schema refs do not contain namespace separators', function () {
    $spec = json_decode(
        File::get(resource_path('api/openapi.json')),
        associative: true,
    );

    $refs = [];
    collectRefs($spec, $refs);

    foreach ($refs as $ref) {
        expect($ref)->not->toContain('\\', "Found namespace separator in \$ref: {$ref}");
        // After JSON pointer resolution, forward slashes in the schema name
        // (beyond the #/components/schemas/ prefix) would break tools like Orval.
        $schemaName = str_replace('#/components/schemas/', '', $ref);
        expect($schemaName)->not->toContain('/', "Found forward slash in schema name: {$schemaName}");
    }
});

test('openapi spec path parameters are not overwritten by form request query parameters', function () {
    $spec = json_decode(
        File::get(resource_path('api/openapi.json')),
        associative: true,
    );

    foreach ($spec['paths'] as $path => $methods) {
        // Extract path parameter names from the URI template
        preg_match_all('/\{(\w+)\}/', $path, $matches);
        $pathParamNames = $matches[1] ?? [];

        foreach ($methods as $method => $operation) {
            $parameters = $operation['parameters'] ?? [];

            foreach ($parameters as $parameter) {
                if (in_array($parameter['name'], $pathParamNames, true)) {
                    expect($parameter['in'])->toBe(
                        'path',
                        "Parameter '{$parameter['name']}' in {$method} {$path} should be 'path' but is '{$parameter['in']}'"
                    );
                    expect($parameter['required'] ?? false)->toBeTrue();
                }
            }
        }
    }
});

test('openapi spec component schema keys do not contain namespace separators', function () {
    $spec = json_decode(
        File::get(resource_path('api/openapi.json')),
        associative: true,
    );

    $schemas = $spec['components']['schemas'] ?? [];

    foreach (array_keys($schemas) as $schemaKey) {
        expect($schemaKey)->not->toContain('\\', "Schema key contains backslash: {$schemaKey}");
        expect($schemaKey)->not->toContain('/', "Schema key contains forward slash: {$schemaKey}");
    }
});

test('openapi spec uses nested array items for translation key upload request bodies', function () {
    $spec = json_decode(
        File::get(resource_path('api/openapi.json')),
        associative: true,
    );

    $schema = $spec['paths']['/api/projects/{project}/translation-keys']['post']['requestBody']['content']['application/json']['schema'];

    expect($schema['properties']['entries']['type'] ?? null)->toBe('array');
    expect($schema['properties']['entries']['items']['type'] ?? null)->toBe('object');
    expect($schema['properties']['entries']['items']['properties']['translationKey']['type'] ?? null)->toBe('string');
    expect($schema['properties'])->not->toHaveKey('entries.*.translationKey');
    expect($schema['properties'])->not->toHaveKey('entries.*.sourceValue');
    expect($schema['properties'])->not->toHaveKey('entries.*.sourceLanguage');
});

/**
 * Recursively collect all $ref values from the spec.
 *
 * @param  array<string, mixed>  $data
 * @param  list<string>  $refs
 */
function collectRefs(array $data, array &$refs): void
{
    foreach ($data as $key => $value) {
        if ($key === '$ref' && is_string($value)) {
            $refs[] = $value;
        } elseif (is_array($value)) {
            collectRefs($value, $refs);
        }
    }
}
