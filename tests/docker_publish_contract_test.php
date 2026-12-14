<?php
/**
 * Phase 1.3: Docker image contract (Dockerfile + GHCR publish workflow).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function docker_contract_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
}

$dockerfile = (string) file_get_contents($root . '/Dockerfile');
$compose = (string) file_get_contents($root . '/docker-compose.yml');
$workflow = (string) file_get_contents($root . '/.github/workflows/docker-publish.yml');

docker_contract_assert(str_contains($dockerfile, 'ENV BIRKLY_DATA=/app/data'), 'Dockerfile sets BIRKLY_DATA');
docker_contract_assert(str_contains($dockerfile, 'EXPOSE 80'), 'Dockerfile exposes port 80');
docker_contract_assert(str_contains($dockerfile, 'HEALTHCHECK'), 'Dockerfile defines HEALTHCHECK');
docker_contract_assert(str_contains($dockerfile, 'BIRKLY_BUILD_REVISION'), 'Dockerfile bakes build revision');
docker_contract_assert(str_contains($compose, '8080:80'), 'docker-compose maps host 8080 to container 80');
docker_contract_assert(str_contains($compose, 'birkly-data:/app/data'), 'docker-compose documents data volume');
docker_contract_assert(str_contains($workflow, 'ghcr.io/raaakete/birkly'), 'GHCR workflow targets ghcr.io/raaakete/birkly');
docker_contract_assert(str_contains($workflow, 'release:') && str_contains($workflow, 'published'), 'GHCR workflow hooks release publish');
docker_contract_assert(
    str_contains($workflow, "value=latest,enable=\${{ github.event_name == 'release' }}"),
    'GHCR latest tag only on release publish'
);
$nginxDocker = (string) file_get_contents($root . '/docker/nginx-site.conf');
docker_contract_assert(str_contains($nginxDocker, 'absolute_redirect off'), 'nginx docker config keeps request port on redirects');
docker_contract_assert(
    str_contains($nginxDocker, 'fastcgi_param HTTP_HOST $http_host;'),
    'nginx docker config passes full Host header (with port) to PHP'
);

$readme = (string) file_get_contents($root . '/README.md');
docker_contract_assert(str_contains($readme, 'ghcr.io/raaakete/birkly'), 'README documents GHCR image');

exit($failures > 0 ? 1 : 0);