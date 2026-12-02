<?php

namespace Kreatif\ValidusShopifyBridge\Tests\Feature;

use Illuminate\Support\Facades\File;
use Kreatif\ValidusShopifyBridge\Tests\TestCase;

class PublishSkillTest extends TestCase
{
    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('.claude/skills/validus-shopify-bridge'));

        parent::tearDown();
    }

    public function test_it_publishes_the_skill_into_the_apps_claude_skills_directory(): void
    {
        $target = base_path('.claude/skills/validus-shopify-bridge/SKILL.md');
        File::deleteDirectory(dirname($target));

        $this->artisan('vendor:publish', ['--tag' => 'validus-shopify-skill'])->assertSuccessful();

        $this->assertFileEquals(__DIR__.'/../../skills/validus-shopify-bridge/SKILL.md', $target);
    }
}
