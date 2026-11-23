<?php

namespace Tests\Feature;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The conformance suite runs on pull requests that touch OIDC code
 * (decision 8), which isn't only under app/Oidc: the models, migrations
 * and commands, the login page the bridge signs in on. So the workflow
 * lists what can't change the IdP's behaviour, not what can.
 */
class ConformanceWorkflowTest extends TestCase
{
    public function test_every_pull_request_runs_it_but_one_that_only_changes_docs_or_php_tests()
    {
        $pullRequest = Yaml::parseFile(base_path('.github/workflows/conformance.yml'))['on']['pull_request'];

        $this->assertArrayNotHasKey('paths', $pullRequest);
        $this->assertNotEmpty($pullRequest['paths-ignore']);

        foreach ($pullRequest['paths-ignore'] as $pattern) {
            $this->assertMatchesRegularExpression('#^(docs/\*\*|tests/(Feature|Unit)/\*\*|\*\*\.md)$#', $pattern);
        }
    }
}
