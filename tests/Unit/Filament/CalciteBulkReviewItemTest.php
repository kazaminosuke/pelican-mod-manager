<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Filament;

use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Kazaminosuke\ModManager\Filament\Server\Pages\ModManagerPage;
use PHPUnit\Framework\TestCase;

final class CalciteBulkReviewItemPage extends ModManagerPage
{
    /** @param array<string, mixed> $review */
    public function itemForTest(array $review): string
    {
        return $this->calciteBulkReviewItem($review);
    }
}

final class CalciteBulkReviewItemTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();
        $container = new Container();
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'strings', [
            'version' => [
                'calcite_bulk_item' => ':title (:project_id), :current → :target. :risk',
                'calcite_variant_changed' => 'Runs as :to instead of :from.',
            ],
            'calcite' => ['added_capabilities' => 'Also requests :capabilities.'],
            'page' => ['unknown' => 'unknown'],
        ], 'pelican-mod-manager');
        $container->instance('translator', new Translator($loader, 'en'));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    public function test_a_review_with_added_capabilities_renders_one_line(): void
    {
        $line = (new CalciteBulkReviewItemPage())->itemForTest([
            'project_id' => 'ridgeline',
            'title' => 'Ridgeline',
            'current' => '0.3.1',
            'target' => '0.4.0',
            'from' => 'WASM Sandboxed',
            'to' => 'WASM Sandboxed',
            'added' => ['persistence'],
            'token' => 'token',
        ]);

        self::assertSame('Ridgeline (ridgeline), 0.3.1 → 0.4.0. Also requests persistence.', $line);
    }

    public function test_a_dependency_plan_review_renders_its_steps(): void
    {
        $line = (new CalciteBulkReviewItemPage())->itemForTest([
            'project_id' => 'bedrock-bridge',
            'title' => 'Bedrock Bridge',
            'current' => null,
            'target' => '0.2.0',
            'steps' => [['id' => 'bedrock-identity', 'version' => '0.2.0', 'update' => true, 'review' => null]],
            'token' => 'token',
        ]);

        self::assertStringStartsWith('Bedrock Bridge (bedrock-bridge), unknown → 0.2.0.', $line);
        self::assertStringContainsString('bedrock-identity 0.2.0', $line);
    }
}
