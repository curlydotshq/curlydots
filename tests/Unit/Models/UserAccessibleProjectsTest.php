<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('accessible projects returns only projects from teams the user belongs to', function (): void {
    $user = User::factory()->create();

    $memberTeam = Team::factory()->create();
    $memberTeam->users()->attach($user->id, ['role' => 'member']);

    $otherTeam = Team::factory()->create();

    Project::factory()->create([
        'team_id' => $memberTeam->id,
        'name' => 'Project Alpha',
        'slug' => 'project-alpha',
    ]);

    Project::factory()->create([
        'team_id' => $memberTeam->id,
        'name' => 'Project Beta',
        'slug' => 'project-beta',
    ]);

    Project::factory()->create([
        'team_id' => $otherTeam->id,
        'name' => 'Project Hidden',
        'slug' => 'project-hidden',
    ]);

    $projects = $user->accessibleProjects()
        ->orderBy('projects.name')
        ->get();

    expect($projects->pluck('slug')->all())
        ->toBe([
            'project-alpha',
            'project-beta',
        ]);
});

test('accessible projects query is join based', function (): void {
    $user = User::factory()->create();

    $sql = strtolower($user->accessibleProjects()->toSql());
    $bindings = $user->accessibleProjects()->getBindings();

    expect($sql)->toContain(' join ')
        ->and($sql)->toContain('team_user')
        ->and($bindings)->toContain($user->id);
});
