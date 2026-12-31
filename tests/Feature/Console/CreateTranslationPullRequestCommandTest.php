<?php

use Illuminate\Support\Facades\Artisan;

test('manual translation pull request command is not registered', function (): void {
    expect(Artisan::all())->not->toHaveKey('translations:create-pr');
});
