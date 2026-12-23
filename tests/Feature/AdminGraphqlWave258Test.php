<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGraphqlWave258Test extends TestCase
{
    use RefreshDatabase;

    public function test_docker_stack_docs_and_compose_present(): void
    {
        $this->requireRepoPath('docker-compose.yml');
        $this->seed();

        $compose = base_path('docker-compose.yml');
        $dockerfile = base_path('docker/Dockerfile');
        $entrypoint = base_path('docker/entrypoint.sh');
        $dockerReadme = base_path('docker/README.md');

        $this->assertFileExists($compose);
        $this->assertFileExists($dockerfile);
        $this->assertFileExists($entrypoint);
        $this->assertFileExists($dockerReadme);

        $readme = (string) file_get_contents($dockerReadme);
        $this->assertStringContainsString('docker compose up --build', $readme);
        $this->assertStringContainsString('Meilisearch', $readme);
        $this->assertStringContainsString('/api/v1/store/docs', $readme);

        $composeBody = (string) file_get_contents($compose);
        $this->assertStringContainsString('mysql:', $composeBody);
        $this->assertStringContainsString('redis:', $composeBody);
        $this->assertStringContainsString('meilisearch:', $composeBody);
        $this->assertStringContainsString('shop:', $composeBody);

        // The root README is a product guide now; it links docs/INSTALL.md, which links the Docker guide.
        $rootReadme = (string) file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('docs/INSTALL.md', $rootReadme);
        $install = (string) file_get_contents(base_path('docs/INSTALL.md'));
        $this->assertStringContainsString('docker/README.md', $install);
    }
}
