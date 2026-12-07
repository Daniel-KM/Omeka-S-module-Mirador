<?php declare(strict_types=1);

namespace MiradorTest\View\Helper;

use CommonTest\AbstractHttpControllerTestCase;
use Mirador\View\Helper\Mirador;
use MiradorTest\MiradorTestTrait;

/**
 * Tests for the Mirador view helper.
 */
class MiradorTest extends AbstractHttpControllerTestCase
{
    use MiradorTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function testViewHelperIsRegistered(): void
    {
        $services = $this->getServiceLocator();
        $viewHelperManager = $services->get('ViewHelperManager');
        $this->assertTrue($viewHelperManager->has('mirador'));
    }

    public function testViewHelperIsInstantiable(): void
    {
        $services = $this->getServiceLocator();
        $viewHelperManager = $services->get('ViewHelperManager');
        $helper = $viewHelperManager->get('mirador');
        $this->assertInstanceOf(Mirador::class, $helper);
    }

    public function testHelperExtendsAbstractHelper(): void
    {
        $helper = new Mirador();
        $this->assertInstanceOf(\Laminas\View\Helper\AbstractHelper::class, $helper);
    }

    public function testHelperIsInvokable(): void
    {
        $this->assertTrue(is_callable(new Mirador()));
    }

    public function testHelperReturnsEmptyStringForEmptyResource(): void
    {
        $services = $this->getServiceLocator();
        $viewHelperManager = $services->get('ViewHelperManager');
        $helper = $viewHelperManager->get('mirador');
        // Passing null/empty should return empty string.
        $this->assertEquals('', $helper(null));
        $this->assertEquals('', $helper([]));
    }

    public function testHelperAcceptsThemeInConstructor(): void
    {
        // Test constructor with null theme (no site context).
        $helper = new Mirador(null);
        $this->assertInstanceOf(Mirador::class, $helper);
    }

    /**
     * Call the protected check of displayable medias for a version.
     *
     * Real medias are used, because the helper of the module Iiif Server, when
     * installed, requires them.
     */
    protected function hasManagedMedia(string $version, array $mediaTypes): bool
    {
        $services = $this->getServiceLocator();
        $api = $services->get('Omeka\ApiManager');
        $data = ['o:is_public' => true, 'o:media' => []];
        foreach ($mediaTypes as $index => $mediaType) {
            $data['o:media'][] = ['o:ingester' => 'html', 'html' => (string) $index];
        }
        $item = $api->create('items', $data)->getContent();
        try {
            $connection = $services->get('Omeka\Connection');
            $entityManager = $services->get('Omeka\EntityManager');
            foreach ($item->media() as $index => $media) {
                $connection->executeStatement(
                    'UPDATE `media` SET `media_type` = ?, `renderer` = "file" WHERE `id` = ?',
                    [$mediaTypes[$index], $media->id()]
                );
                $entityManager->refresh($entityManager->find(\Omeka\Entity\Media::class, $media->id()));
            }
            $medias = $api->read('items', $item->id())->getContent()->media();

            $helper = $services->get('ViewHelperManager')->get('mirador');
            $helper->setView($services->get('ViewRenderer'));
            $property = new \ReflectionProperty($helper, 'version');
            $property->setAccessible(true);
            $property->setValue($helper, $version);
            $method = new \ReflectionMethod($helper, 'hasManagedMedia');
            $method->setAccessible(true);
            return $method->invoke($helper, $medias);
        } finally {
            $api->delete('items', $item->id());
        }
    }

    public function testPdfIsDisplayedWhenItsPagesAreImages(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $previous = $settings->get('iiifserver_manifest_pdf_pages');
        try {
            $settings->set('iiifserver_manifest_pdf_pages', true);
            $this->assertTrue($this->hasManagedMedia('3', ['application/pdf']));
            $this->assertTrue($this->hasManagedMedia('4', ['application/pdf']));
            $this->assertTrue($this->hasManagedMedia('2', ['application/pdf']));

            $settings->set('iiifserver_manifest_pdf_pages', false);
            $this->assertFalse($this->hasManagedMedia('3', ['application/pdf']));
            $this->assertFalse($this->hasManagedMedia('2', ['application/pdf']));
        } finally {
            $settings->set('iiifserver_manifest_pdf_pages', $previous);
        }
    }

    public function testImagesAudioAndVideoAreDisplayed(): void
    {
        $this->assertTrue($this->hasManagedMedia('3', ['text/plain', 'image/jpeg']));
        $this->assertTrue($this->hasManagedMedia('4', ['video/mp4']));
        $this->assertTrue($this->hasManagedMedia('2', ['image/png']));
        $this->assertFalse($this->hasManagedMedia('2', ['audio/mpeg']));
        $this->assertFalse($this->hasManagedMedia('3', ['text/plain']));
    }
}
