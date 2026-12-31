<?php

namespace App\Providers;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTime;
use DateTimeImmutable;
use Spatie\LaravelData\Optional;
use Spatie\LaravelTypeScriptTransformer\TypeScriptTransformerApplicationServiceProvider;
use Spatie\TypeScriptTransformer\Transformers\AttributedClassTransformer;
use Spatie\TypeScriptTransformer\TypeScriptTransformerConfigFactory;
use Spatie\TypeScriptTransformer\Writers\FlatModuleWriter;

class TypeScriptTransformerServiceProvider extends TypeScriptTransformerApplicationServiceProvider
{
    protected function configure(TypeScriptTransformerConfigFactory $config): void
    {
        $config
            ->transformer(AttributedClassTransformer::class)
            ->transformDirectories(...(glob(app_path('Modules/*/Data'), GLOB_ONLYDIR) ?: []))
            ->replaceType(Optional::class, 'undefined')
            ->outputDirectory(base_path('frontend/src/types'))
            ->writer(new FlatModuleWriter('generated.d.ts'))
            ->withoutManifest();

        foreach ([DateTime::class, DateTimeImmutable::class, CarbonInterface::class, CarbonImmutable::class, Carbon::class] as $type) {
            $config->replaceType($type, 'string');
        }
    }
}
