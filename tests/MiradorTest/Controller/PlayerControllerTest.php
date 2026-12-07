<?php declare(strict_types=1);

namespace MiradorTest\Controller;

use CommonTest\AbstractHttpControllerTestCase;
use MiradorTest\MiradorTestTrait;

/**
 * Tests for the Mirador player controller (embed player).
 *
 * Routes tested:
 * - /item/{id}/mirador
 * - /item-set/{id}/mirador
 */
class PlayerControllerTest extends AbstractHttpControllerTestCase
{
    use MiradorTestTrait;

    /**
     * @var int[] Ids of the resources created during the test, by type.
     */
    protected array $createdIds = ['items' => [], 'item_sets' => []];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->loginAdmin();
        foreach ($this->createdIds as $resourceName => $ids) {
            foreach ($ids as $id) {
                try {
                    $this->api()->delete($resourceName, $id);
                } catch (\Exception $e) {
                    // Ignore cleanup errors.
                }
            }
        }
        $this->createdIds = ['items' => [], 'item_sets' => []];
        parent::tearDown();
    }

    // =========================================================================
    // Routes
    // =========================================================================

    public function testPlayActionForItemIsAccessible(): void
    {
        $item = $this->createResource('items', true);
        $this->dispatch('/item/' . $item->id() . '/mirador');
        $this->assertResponseStatusCode(200);
        // The route resolves the controller alias, not the canonical name.
        $this->assertControllerName('Mirador\Controller\Item');
        $this->assertActionName('play');
    }

    public function testPlayActionForItemSetIsAccessible(): void
    {
        $itemSet = $this->createResource('item_sets', true);
        $this->dispatch('/item-set/' . $itemSet->id() . '/mirador');
        $this->assertResponseStatusCode(200);
        $this->assertControllerName('Mirador\Controller\ItemSet');
        $this->assertActionName('play');
    }

    // =========================================================================
    // Response content
    // =========================================================================

    public function testPlayActionRendersTerminalView(): void
    {
        $item = $this->createResource('items', true);
        $this->dispatch('/item/' . $item->id() . '/mirador');
        $body = $this->getResponse()->getBody();
        // A terminal view is a full html document.
        $this->assertStringContainsString('<!DOCTYPE', $body);
        $this->assertStringContainsString('</html>', $body);
        $this->assertStringContainsString('<title>', $body);
        $this->assertStringContainsString('jquery', $body);
    }

    public function testPdfIsDisplayedWhenItsPagesAreImages(): void
    {
        if (!$this->getServiceLocator()->get('ViewHelperManager')->has('iiifUrl')) {
            $this->markTestSkipped('Requires the module Iiif Server.');
        }
        $item = $this->createResource('items', true, ['application/pdf']);
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $previous = $settings->get('iiifserver_manifest_pdf_pages');
        try {
            $settings->set('iiifserver_manifest_pdf_pages', true);
            $this->dispatch('/item/' . $item->id() . '/mirador');
            $this->assertResponseStatusCode(200);
            $this->assertStringContainsString('/manifest', $this->getResponse()->getBody());

            $settings->set('iiifserver_manifest_pdf_pages', false);
            $this->reset();
            $this->loginAdmin();
            $this->dispatch('/item/' . $item->id() . '/mirador');
            $this->assertStringNotContainsString('/manifest', $this->getResponse()->getBody());
        } finally {
            $settings->set('iiifserver_manifest_pdf_pages', $previous);
        }
    }

    // =========================================================================
    // Access control
    // =========================================================================

    public function testPublicItemIsAccessibleWithoutAuth(): void
    {
        $item = $this->createResource('items', true);
        $this->dispatchUnauthenticated('/item/' . $item->id() . '/mirador');
        $this->assertResponseStatusCode(200);
    }

    public function testPrivateItemIsNotAccessibleWithoutAuth(): void
    {
        $item = $this->createResource('items', false);
        $this->dispatchUnauthenticated('/item/' . $item->id() . '/mirador');
        $statusCode = $this->getResponse()->getStatusCode();
        $this->assertTrue(
            in_array($statusCode, [403, 404]),
            'Private item should return 403 or 404 for unauthenticated user, got ' . $statusCode
        );
    }

    public function testPrivateItemIsAccessibleForAdmin(): void
    {
        $item = $this->createResource('items', false);
        $this->dispatch('/item/' . $item->id() . '/mirador');
        $this->assertResponseStatusCode(200);
    }

    // =========================================================================
    // Errors
    // =========================================================================

    public function testNonExistentResourceReturns404(): void
    {
        $this->dispatch('/item/999999/mirador');
        $this->assertResponseStatusCode(404);
    }

    public function testNonExistentResourceReturns404WithoutAuth(): void
    {
        // The controller is public: a missing resource is not found, not
        // forbidden.
        $this->dispatchUnauthenticated('/item/999999/mirador');
        $this->assertResponseStatusCode(404);
    }

    public function testInvalidControllerReturns404(): void
    {
        // Route constraint: the controller is item or item-set.
        $this->dispatch('/media/1/mirador');
        $this->assertResponseStatusCode(404);
    }

    public function testNonNumericIdReturns404(): void
    {
        $this->dispatch('/item/abc/mirador');
        $this->assertResponseStatusCode(404);
    }

    /**
     * Create an item or an item set, with medias of the specified types.
     */
    protected function createResource(string $resourceName, bool $isPublic, array $mediaTypes = [])
    {
        $data = ['o:is_public' => $isPublic];
        foreach ($mediaTypes as $index => $mediaType) {
            $data['o:media'][] = ['o:ingester' => 'html', 'html' => (string) $index];
        }
        $resource = $this->api()->create($resourceName, $data)->getContent();
        $this->createdIds[$resourceName][] = $resource->id();
        if ($mediaTypes) {
            $connection = $this->getServiceLocator()->get('Omeka\Connection');
            foreach ($resource->media() as $index => $media) {
                $connection->executeStatement(
                    'UPDATE `media` SET `media_type` = ?, `renderer` = "file", `has_original` = 1, `storage_id` = ?, `extension` = "pdf" WHERE `id` = ?',
                    [$mediaTypes[$index], 'test-mirador-' . $media->id(), $media->id()]
                );
            }
            $this->getServiceLocator()->get('Omeka\EntityManager')->clear();
            $this->loginAdmin();
            $resource = $this->api()->read($resourceName, $resource->id())->getContent();
        }
        return $resource;
    }
}
