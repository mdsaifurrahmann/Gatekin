<?php

use App\Support\AgentSignature;

it('builds the canonical string the agent signs', function () {
    expect(AgentSignature::canonical('post', '/api/agent/v1/sync', '1765238400', 'nonce-123', '{}'))
        ->toBe("POST\n/api/agent/v1/sync\n1765238400\nnonce-123\n".hash('sha256', '{}'));
});

it('matches a known HMAC vector shared with the Rust client', function () {
    expect(AgentSignature::sign('secret', 'POST', '/api/agent/v1/sync', '1765238400', 'nonce-123', '{}'))
        ->toBe('304ef7db119e7c6c480f7a4076eb84926ac70ad8c5f075d1cda00274d40206dc');
});
