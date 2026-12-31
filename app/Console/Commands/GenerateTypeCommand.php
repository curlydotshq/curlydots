<?php

namespace App\Console\Commands;

use Illuminate\Support\Facades\File;
use MartinPham\TypeGenerator\Commands\GenerateTypeCommand as BaseGenerateTypeCommand;

class GenerateTypeCommand extends BaseGenerateTypeCommand
{
    public function handle(): int
    {
        $result = parent::handle();

        if ($result !== self::SUCCESS) {
            return $result;
        }

        foreach (config('type-generator.route_prefixes', []) as $config) {
            $output = $config['output'] ?? null;

            if (! is_string($output) || ! File::exists($output)) {
                continue;
            }

            $spec = json_decode(File::get($output), true);
            if (! is_array($spec) || ! isset($spec['paths']) || ! is_array($spec['paths'])) {
                continue;
            }

            $spec['paths'] = $this->normalizePaths($spec['paths']);
            $contents = json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

            if (! is_string($contents)) {
                continue;
            }

            File::put(
                $output,
                $contents,
            );
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $paths
     * @return array<string, mixed>
     */
    private function normalizePaths(array $paths): array
    {
        foreach ($paths as $path => $operations) {
            if (! is_array($operations)) {
                continue;
            }

            preg_match_all('/\{(\w+)\}/', $path, $matches);
            $pathParameterNames = $matches[1];

            foreach ($operations as $method => $operation) {
                if (! is_array($operation)) {
                    continue;
                }

                foreach ($operation['parameters'] ?? [] as $index => $parameter) {
                    if (is_array($parameter) && in_array($parameter['name'] ?? null, $pathParameterNames, true)) {
                        $paths[$path][$method]['parameters'][$index]['in'] = 'path';
                        $paths[$path][$method]['parameters'][$index]['required'] = true;
                    }
                }

                if (! isset($operation['requestBody']['content']) || ! is_array($operation['requestBody']['content'])) {
                    continue;
                }

                foreach ($operation['requestBody']['content'] as $contentType => $content) {
                    if (! is_array($content) || ! isset($content['schema']) || ! is_array($content['schema'])) {
                        continue;
                    }

                    $paths[$path][$method]['requestBody']['content'][$contentType]['schema'] = $this->normalizeSchema($content['schema']);
                }
            }
        }

        return $paths;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function normalizeSchema(array $schema): array
    {
        if (($schema['type'] ?? null) === 'object' && isset($schema['properties']) && is_array($schema['properties'])) {
            $schema['properties'] = $this->normalizeProperties($schema['properties']);

            foreach ($schema['properties'] as $property => $propertySchema) {
                if (is_array($propertySchema)) {
                    $schema['properties'][$property] = $this->normalizeSchema($propertySchema);
                }
            }
        }

        if (($schema['type'] ?? null) === 'array' && isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $this->normalizeSchema($schema['items']);
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private function normalizeProperties(array $properties): array
    {
        $normalized = [];

        foreach ($properties as $property => $propertySchema) {
            if (! is_array($propertySchema)) {
                continue;
            }

            $this->insertProperty($normalized, explode('.', $property), $propertySchema);
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $segments
     * @param array<string, mixed> $propertySchema
     */
    private function insertProperty(array &$properties, array $segments, array $propertySchema): void
    {
        $segment = array_shift($segments);

        if ($segment === null || $segment === '') {
            return;
        }

        if ($segments === []) {
            $existing = $properties[$segment] ?? null;
            $existingType = is_array($existing) ? ($existing['type'] ?? null) : null;

            if ($existingType !== 'object' && $existingType !== 'array') {
                $properties[$segment] = $propertySchema;
            }

            return;
        }

        if ($segments[0] === '*') {
            $existing = $properties[$segment] ?? null;
            $existingType = is_array($existing) ? ($existing['type'] ?? null) : null;

            if ($existingType !== 'array') {
                $properties[$segment] = [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [],
                    ],
                ];
            }

            array_shift($segments);

            if ($segments === []) {
                $properties[$segment]['items'] = $propertySchema;

                return;
            }

            $items = $properties[$segment]['items'] ?? null;
            $itemsType = is_array($items) ? ($items['type'] ?? null) : null;
            if ($itemsType !== 'object') {
                $properties[$segment]['items'] = [
                    'type' => 'object',
                    'properties' => [],
                ];
            }

            /** @var array<string, mixed> $itemProperties */
            $itemProperties = $properties[$segment]['items']['properties'];
            $this->insertProperty($itemProperties, $segments, $propertySchema);
            $properties[$segment]['items']['properties'] = $itemProperties;

            return;
        }

        $existing = $properties[$segment] ?? null;
        $existingType = is_array($existing) ? ($existing['type'] ?? null) : null;

        if ($existingType !== 'object') {
            $properties[$segment] = [
                'type' => 'object',
                'properties' => [],
            ];
        }

        /** @var array<string, mixed> $nestedProperties */
        $nestedProperties = $properties[$segment]['properties'];
        $this->insertProperty($nestedProperties, $segments, $propertySchema);
        $properties[$segment]['properties'] = $nestedProperties;
    }
}
