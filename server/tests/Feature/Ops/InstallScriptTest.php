<?php

it('serves install scripts with the configured download url', function (string $route, string $needle) {
    config(['gatekin.agent_download_url' => 'https://downloads.example.test/gatekin/']);

    $response = $this->get(route($route))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect($response->getContent())
        ->toContain('https://downloads.example.test/gatekin')
        ->not->toContain('__DOWNLOAD_URL__')
        ->toContain($needle);
})->with([
    ['install.macos', 'install --server "$SERVER" --token "$TOKEN"'],
    ['install.windows', 'install --server $Server --token $Token'],
]);

it('verifies the download checksum before installing', function (string $route) {
    expect($this->get(route($route))->getContent())->toContain('SHA256SUMS')->toContain('checksum');
})->with(['install.macos', 'install.windows']);
