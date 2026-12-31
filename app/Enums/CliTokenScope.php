<?php

namespace App\Enums;

enum CliTokenScope: string
{
    case TranslationsRead = 'translations:read';
    case TranslationsWrite = 'translations:write';
    case Wildcard = '*';

    /**
     * Get all scope values as an array of strings.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(fn(self $scope) => $scope->value, self::cases());
    }

    /**
     * Get all non-wildcard scopes.
     *
     * @return array<self>
     */
    public static function regular(): array
    {
        return array_filter(self::cases(), fn(self $scope) => $scope !== self::Wildcard);
    }
}
