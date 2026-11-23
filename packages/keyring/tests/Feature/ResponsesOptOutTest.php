<?php

namespace Lanyard\Keyring\Tests\Feature;

use Keyring\Contracts\Responses\EnrollmentRequiredResponse;
use Keyring\Contracts\Responses\PasswordChangeRequiredResponse;
use Keyring\Contracts\Responses\SignedOutResponse;
use Keyring\Contracts\Responses\StatusResponse;
use Keyring\Facades\Keyring;
use Lanyard\Keyring\Tests\TestCase;

/**
 * An app that swaps Keyring's answers itself keeps them
 * (lanyard-keyring.responses): StatusResponse, the one the adapter swaps,
 * and the three it no longer does since keyring 0.3, which would fail here
 * if a swap of them came back that the flag doesn't turn off.
 */
final class ResponsesOptOutTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-keyring.responses', false);
    }

    public function test_keyrings_own_answers_stay(): void
    {
        $answers = [
            SignedOutResponse::class => ['reason' => 'revoked'],
            EnrollmentRequiredResponse::class => [],
            PasswordChangeRequiredResponse::class => [],
            StatusResponse::class => ['status' => 'password-updated'],
        ];

        foreach ($answers as $contract => $arguments) {
            $this->assertStringStartsWith('Keyring\\Http\\Responses\\', Keyring::response($contract, ...$arguments)::class);
        }
    }
}
