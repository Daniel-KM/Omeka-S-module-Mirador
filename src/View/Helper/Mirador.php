<?php declare(strict_types=1);

namespace Mirador\View\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Site\Theme\Theme;

class Mirador extends AbstractHelper
{
    /**
     * @var \Omeka\Site\Theme\Theme
     *
     * The current theme, if any.
     */
    protected $currentTheme;

    /**
     * @var bool
     */
    protected $isSite;

    /**
     * @var string
     *
     * "2" or "3" or "4" (main version of Mirador).
     */
    protected $version;

    /**
     * @var AbstractResourceEntityRepresentation|AbstractResourceEntityRepresentation[]
     */
    protected $resource;

    /**
     * Construct the helper.
     *
     * @param Theme|null $currentTheme
     */
    public function __construct(?Theme $currentTheme = null)
    {
        $this->currentTheme = $currentTheme;
    }

    /**
     * Get the Mirador Viewer for the provided resource.
     *
     * Proxies to {@link render()}.
     *
     * @param AbstractResourceEntityRepresentation|AbstractResourceEntityRepresentation[] $resource
     * @param array $options
     * @return string Html string corresponding to the viewer.
     */
    public function __invoke($resource, $options = []): string
    {
        if (empty($resource)) {
            return '';
        }

        $this->resource = $resource;

        $view = $this->getView();
        $this->isSite = $view->status()->isSiteRequest();
        $setting = $this->isSite ? $view->plugin('siteSetting') : $view->plugin('setting');
        $this->version = (string) $setting('mirador_version', '4');

        // If the manifest is not provided in metadata, point to the manifest
        // created from Omeka files only when the Iiif Server is installed.
        $iiifServerIsActive = $view->getHelperPluginManager()->has('iiifUrl');

        $isCollection = is_array($resource);

        // Prepare the url of the manifest for a dynamic collection.
        if ($isCollection) {
            if (!$iiifServerIsActive) {
                return '';
            }
            // Convert media to their parent items for the collection, since
            // the iiifserver/set route only handles items and item sets.
            $collectionResources = [];
            $seen = [];
            foreach ($resource as $res) {
                // Media and DigitalObject are file-bearing children whose
                // manifest is the parent item's manifest.
                if (in_array($res->resourceName(), ['media', 'digital_objects'], true)) {
                    $parent = $res->item();
                    if (!$parent) {
                        continue;
                    }
                    $res = $parent;
                }
                $id = $res->id();
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $collectionResources[] = $res;
                }
            }
            if (!$collectionResources) {
                return '';
            }
            if (count($collectionResources) === 1) {
                $resource = reset($collectionResources);
            } else {
                $urlManifest = $view->iiifUrl($collectionResources);
                return $this->render($urlManifest, $options, 'multiple');
            }
        }

        // Prepare the url for the manifest of a record after additional checks.
        $resourceName = $resource->resourceName();

        // For a media or a digital object, use the parent item manifest.
        if (in_array($resourceName, ['media', 'digital_objects'], true)) {
            $parent = $resource->item();
            if (!$parent) {
                return '';
            }
            $resource = $parent;
            $resourceName = 'items';
        }

        if (!in_array($resourceName, ['items', 'item_sets'])) {
            return '';
        }

        // Determine the url of the manifest from a field in the metadata.
        $externalManifest = $view->iiifManifestExternal($resource, $iiifServerIsActive);
        if ($externalManifest) {
            // For next process, the url should be absolute.
            if (substr($externalManifest, 0, 4) !== 'http') {
                // ServerUrl is not available, neither the router baseUrl
                // $serverUrl = $view->get('ServerUrl')('/');
                // $serverUrl = $resource->getServiceLocator()->get('Router')->getBaseUrl();
                $serverUrl = $view->url('top', [], ['force_canonical' => true]);
                $domain = substr($serverUrl, 0, strpos($serverUrl, '/', 9) + 1);
                $externalManifest = $domain . ltrim($externalManifest, '/');
            }
            return $this->render($externalManifest, $options, $resourceName, true);
        }

        // If the manifest is not provided in metadata, point to the manifest
        // created from Omeka files if the module Iiif Server is enabled.
        if (!$iiifServerIsActive) {
            return '';
        }

        // Some specific checks.
        switch ($resourceName) {
            case 'items':
                /** @var \Omeka\Api\Representation\ItemRepresentation $resource */
                // Currently, an item without files is unprocessable. File-
                // bearing children are medias attached to the item plus digital
                // objects referenced via property values.
                $medias = [];
                foreach ($resource->media() as $m) {
                    $medias[] = $m;
                }
                $seen = [];
                foreach ($resource->values() as $property) {
                    foreach ($property['values'] as $value) {
                        $vr = $value->valueResource();
                        if (!$vr || $vr->resourceName() !== 'digital_objects') {
                            continue;
                        }
                        $id = $vr->id();
                        if (isset($seen[$id])) {
                            continue;
                        }
                        $seen[$id] = true;
                        $medias[] = $vr;
                    }
                }
                if (!count($medias)) {
                    // return $view->translate('This item has no files and is not displayable.');
                    return '';
                }
                if (!$this->hasManagedMedia($medias)) {
                    return '';
                }
                break;
            case 'item_sets':
                /** @var \Omeka\Api\Representation\ItemSetRepresentation $resource */
                if (!$resource->itemCount()) {
                    // return $view->translate('This collection has no item and is not displayable.');
                    return '';
                }
                break;
        }

        /** @see \IiifServer\View\Helper\IiifUrl */
        $urlManifest = $view->iiifUrl($resource);
        return $this->render($urlManifest, $options, $resourceName);
    }

    /**
     * Check if at least one media is displayable by the viewer.
     *
     * The legacy hardcoded "iiif" renderer is used when the module Iiif Server
     * is not installed. The pages of a pdf are displayed as images when the
     * option of Iiif Server is set.
     */
    protected function hasManagedMedia(array $medias): bool
    {
        $view = $this->getView();
        $plugins = $view->getHelperPluginManager();
        $isIiifMedia = $plugins->has('isIiifMedia')
            ? $plugins->get('isIiifMedia')
            : fn ($media, $type = null) => $media->renderer() === 'iiif';

        $isPdfPages = (bool) $view->setting('iiifserver_manifest_pdf_pages');

        if ($this->version === '2') {
            foreach ($medias as $media) {
                $mediaType = (string) $media->mediaType();
                if ($isIiifMedia($media, 'image')
                    || substr($mediaType, 0, 5) === 'image'
                    || ($isPdfPages && $mediaType === 'application/pdf')
                ) {
                    return true;
                }
            }
            return false;
        }

        foreach ($medias as $media) {
            $mediaType = (string) $media->mediaType();
            if ($isIiifMedia($media)
                || in_array(substr($mediaType, 0, 5), ['image', 'audio', 'video'])
                || ($isPdfPages && $mediaType === 'application/pdf')
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Render a mirador viewer for a url, according to options.
     *
     * @param string $urlManifest
     * @param array $options
     * @param string $resourceName
     * @param bool $isExternal If the manifest is managed by Omeka or not.
     * @return string Html code.
     */
    protected function render($urlManifest, array $options = [], $resourceName = null, $isExternal = false)
    {
        if ($this->version === '2') {
            return $this->renderMirador2($urlManifest, $options, $resourceName, $isExternal);
        } elseif ($this->version === '3') {
            return $this->renderMirador3($urlManifest, $options, $resourceName);
        } else {
            return $this->renderMirador4($urlManifest, $options, $resourceName);
        }
    }

    /**
     * Render a mirador viewer v2 for a url, according to options.
     *
     * @param string $urlManifest
     * @param array $options
     * @param string $resourceName
     * @param bool $isExternal If the manifest is managed by Omeka or not.
     * @return string Html code.
     */
    protected function renderMirador2($urlManifest, array $options = [], $resourceName = null, $isExternal = false): string
    {
        static $id = 0;

        $view = $this->view;
        $setting = $this->isSite ? $view->plugin('siteSetting') : $view->plugin('setting');
        $assetUrl = $view->plugin('assetUrl');

        $view->headLink()
            ->appendStylesheet($assetUrl('vendor/mirador-2/css/mirador-combined.min.css', 'Mirador'));
        $view->headScript()
            ->appendFile($assetUrl('vendor/mirador-2/mirador.min.js', 'Mirador'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/mirador-2.js', 'Mirador'), 'text/javascript', ['defer' => 'defer']);

        $view->partial('common/helper/mirador-2-plugins', [
            'plugins' => $setting('mirador_plugins_2', []),
        ]);

        if (!$setting('mirador_skip_default_css', false)) {
            $view->headLink()
                ->appendStylesheet($assetUrl('css/mirador.css', 'Mirador'));
        }

        $viewerId = 'mirador-' . ++$id;
        $config = [
            'id' => $viewerId,
            'buildPath' => $assetUrl('vendor/mirador-2/', 'Mirador', false, false),
        ];

        // TODO Manage locale in Mirador.
        $config['locale'] = substr($this->resolveLocale($setting), 0, 2);

        $data = [];
        $location = '';
        $isCollection = false;
        if ($isExternal) {
            $site = $view->site;
            $location = $site ? $site->title() : '';
        }
        switch ($resourceName) {
            case 'items':
                $data = [[
                    'manifestUri' => $urlManifest,
                    'location' => $location,
                ]];
                $data = $this->appendConfigData($data);
                $config += [
                    'data' => $data,
                    'windowObjects' => [['loadedManifest' => $urlManifest]],
                ];
                $configSet = $setting('mirador_config_item_2', '{}') ?: '{}';
                // TODO Site settings are not checked in page site settings.
                if (json_decode($configSet, true) === null) {
                    $view->logger()->err('Settings for Mirador config of items is not a valid json.'); // @translate
                }
                break;
            case 'item_sets':
            case 'multiple':
                $isCollection = true;
                $data = [[
                    'collectionUri' => $urlManifest,
                    'location' => $location,
                ]];
                if ($resourceName === 'item_sets') {
                    $data = $this->appendConfigData($data);
                }
                $config += [
                    'data' => $data,
                    'openManifestsPage' => true,
                ];
                $configSet = $setting('mirador_config_collection_2', '{}') ?: '{}';
                if (json_decode($configSet, true) === null) {
                    $view->logger()->err('Settings for Mirador config of collections is not a valid json.'); // @translate
                }
                break;
        }

        $placeholders = [
            '__manifestUri__' => json_encode($urlManifest),
            '__canvasID__' => json_encode(
                $isCollection ? null : (substr($urlManifest, 0, -8) . 'canvas/p1')
            ),
        ];
        $configSet = strtr($configSet, $placeholders);
        $configSet = json_decode($configSet, true) ?: [];

        // Since only id, buildPath and data are set, it is possible to use
        // array_merge, array_replace or "+" operator.
        // In javascript, use "jQuery.extend(true, config, siteOptions, options)".
        $config = array_replace_recursive($config, $configSet, $options);

        return $view->partial('common/mirador', [
            'config' => json_encode($config, 448),
            'viewerId' => $viewerId,
        ]);
    }

    /**
     * Render a mirador viewer v3 for a url, according to options.
     *
     * @param string $urlManifest
     * @param array $options
     * @param string $resourceName
     * @return string Html code.
     */
    protected function renderMirador3($urlManifest, array $options = [], $resourceName = null): string
    {
        static $id = 0;

        $view = $this->view;
        $setting = $this->isSite ? $view->plugin('siteSetting') : $view->plugin('setting');

        // No css in Mirador 3: this is a webpack + google roboto.
        $assetUrl = $view->plugin('assetUrl');
        $headScript = $view->headScript();
        // The filter removes empty values that may appear in settings.
        $miradorPlugins = array_filter($setting('mirador_plugins_3', []));

        // Optimize the size of the bundle.
        $internalConfig = false;
        $annotationEndpoint = null;
        if (empty($miradorPlugins)) {
            // Vanilla Mirador.
            $miradorVendorJs = 'vendor/mirador-3/mirador.min.js';
        } elseif (in_array('annotations', $miradorPlugins)) {
            // Heavy Mirador: include Annotation plugin and all others ones.
            $miradorVendorJs = 'vendor/mirador-3/mirador-bundle.min.js';
            $internalConfig = true;
            $annotationEndpoint = $setting('mirador_annotation_endpoint');
        } else {
            // Common or small plugins.
            $miradorVendorJs = 'vendor/mirador-3/mirador-pack.min.js';
        }

        $headScript
            ->appendFile($assetUrl($miradorVendorJs, 'Mirador'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/mirador-3.js', 'Mirador'), 'text/javascript', ['defer' => 'defer']);

        $view->partial('common/helper/mirador-3-plugins', [
            'plugins' => $miradorPlugins,
        ]);

        if (!$setting('mirador_skip_default_css', false)) {
            $view->headLink()
                ->appendStylesheet($assetUrl('css/mirador.css', 'Mirador'));
        }

        $viewerId = 'mirador-' . ++$id;
        $config = [
            'id' => $viewerId,
            'globalMiradorPlugins' => $miradorPlugins,
        ];

        $config['language'] = $this->resolveLocale($setting);

        $data = [];
        $isCollection = false;

        switch ($resourceName) {
            case 'items':
                $data = [
                    'windows' => [[
                        'manifestId' => $urlManifest,
                        'loadedManifest' => $urlManifest,
                    ]],
                ];
                $data = $this->appendConfigData($data);
                $config += $data;
                // TODO Site settings are not checked in page site settings (security only for v3 and v4).
                $configSet = $setting('mirador_config_item_3', '{}') ?: '{}';
                break;
            case 'item_sets':
            case 'multiple':
                $isCollection = true;
                $data = [
                    'windows' => [[
                        'manifestId' => $urlManifest,
                        'loadedManifest' => $urlManifest,
                    ]],
                ];
                if ($resourceName === 'item_sets') {
                    $data = $this->appendConfigData($data);
                }
                $config += $data;
                $configSet = $setting('mirador_config_collection_3', '{}') ?: '{}';
                break;
        }

        // This is js, not json, so no need to check quotes, commas, etc.
        // $config = array_replace_recursive($config, $configSet, $options);
        $configSet = trim($configSet);

        // The admin may forget to wrap config.
        if ($configSet && $configSet !== '{}' && mb_substr($configSet, 0, 1) !== '{') {
            $configSet = "{\n" . $configSet . "\n}";
        }

        if ($internalConfig) {
            $internalConfigAnnotation = <<<'JS'
                annotation: {
                    adapter: (canvasId) => window.miradorAnnotationServerAdapter(canvasId),
                }
                JS;
            $internalConfigWindow = <<<'JS'
                window: {
                    defaultSideBarPanel: 'annotations',
                    sideBarOpenByDefault: false,
                }
                JS;
            if ($configSet && $configSet !== '{}') {
                $hasAnnotation = strpos($configSet, 'annotation:') !== false
                    || strpos($configSet, '"annotation":') !== false
                    || strpos($configSet, "'annotation':") !== false;
                $hasWindow = strpos($configSet, 'window:') !== false
                    || strpos($configSet, '"window":') !== false
                    || strpos($configSet, "'window':") !== false;
                if ($hasAnnotation && $hasWindow) {
                    // Nothing to do.
                } elseif ($hasAnnotation) {
                    $configSet = "{\n$internalConfigWindow,\n" . mb_substr($configSet, 1);
                } elseif ($hasWindow) {
                    $configSet = "{\n$internalConfigAnnotation,\n" . mb_substr($configSet, 1);
                } else {
                    $configSet = "{\n$internalConfigAnnotation,\n$internalConfigWindow,\n" . mb_substr($configSet, 1);
                }
            } else {
                $configSet = "{\n$internalConfigAnnotation,\n$internalConfigWindow,\n}";
            }
        }

        if ($configSet && $configSet !== '{}') {
            if ($options) {
                $configJson = mb_substr(json_encode($config, 448), 0, -1)
                    . ",\n    "
                    . trim(mb_substr($configSet, 1, -1), ", \n\t\r")
                    . ",\n"
                    . mb_substr(json_encode($options, 448), 1);
            } else {
                $configJson = mb_substr(json_encode($config, 448), 0, -2)
                    . ",\n    "
                    . trim(mb_substr($configSet, 1));
            }
        } else {
            $config = array_replace_recursive($config, $options);
            $configJson = json_encode($config, 448);
        }

        return $view->partial('common/mirador', [
            'config' => $configJson,
            'viewerId' => $viewerId,
            'annotationEndpoint' => $annotationEndpoint,
        ]);
    }

    /**
     * Render a mirador viewer v4 for a url, according to options.
     *
     * @param string $urlManifest
     * @param array $options
     * @param string $resourceName
     * @return string Html code.
     */
    protected function renderMirador4($urlManifest, array $options = [], $resourceName = null): string
    {
        static $id = 0;
        static $headInjected = false;

        $view = $this->view;
        $setting = $this->isSite ? $view->plugin('siteSetting') : $view->plugin('setting');

        $assetUrl = $view->plugin('assetUrl');
        $headScript = $view->headScript();
        // The filter removes empty values that may appear in settings.
        $miradorPlugins = array_filter($setting('mirador_plugins', []));

        $internalConfig = false;
        $annotationEndpoint = null;
        if (in_array('annotations', $miradorPlugins)) {
            $internalConfig = true;
            $annotationEndpoint = $setting('mirador_annotation_endpoint');
        }

        if (!$headInjected) {
            $headInjected = true;

            // 1. Import map (MUST be before any <script type="module">).
            $importMapJson = $this->buildImportMap($miradorPlugins);
            $headScript->prependScript($importMapJson, 'importmap', ['noescape' => true]);

            // 2. Plugin selection variables (classic script).
            $pluginPackageMap = $this->getPluginPackageMap($miradorPlugins);
            $setupScript = 'window.__miradorPlugins = '
                . json_encode(array_values($miradorPlugins), 320) . ";\n"
                . 'window.__miradorPluginPackages = '
                . json_encode($pluginPackageMap, 320) . ';';
            $headScript->appendScript($setupScript);

            // 3. ESM init module (implicit defer).
            $headScript->appendFile($assetUrl('js/mirador-4.mjs', 'Mirador'), 'module');

            // 4. CSS for plugins that need it.
            $pluginsEsm = require dirname(__DIR__, 3) . '/data/plugins/plugins-esm.php';
            foreach ($miradorPlugins as $name) {
                if (isset($pluginsEsm[$name]['css'])) {
                    $view->headLink()->appendStylesheet(
                        $assetUrl($pluginsEsm[$name]['css'], 'Mirador')
                    );
                }
            }
        }

        if (!$setting('mirador_skip_default_css', false)) {
            $view->headLink()
                ->appendStylesheet($assetUrl('css/mirador.css', 'Mirador'));
        }

        $viewerId = 'mirador-' . ++$id;
        $config = [
            'id' => $viewerId,
        ];

        $config['language'] = $this->resolveLocale($setting);

        // i18next fallback: when the primary locale is not bundled with Mirador
        // (e.g. Breton "br"), let the viewer degrade to a fully translated
        // language instead of mixing untranslated keys. The admin opts in via
        // the per-site mirador_locale_fallback setting.
        $fallback = strtr((string) $setting('mirador_locale_fallback', ''), ['_' => '-']);
        if ($fallback !== '') {
            $config['i18n'] = ['fallbackLng' => $fallback];
        }

        // Module-supplied translations: any locale shipped under
        // modules/Mirador/asset/locales/<code>/translation.json is auto-loaded
        // into i18n.resources so an unsupported-by-upstream locale (Breton "br"
        // is shipped by default) becomes available without rebuilding the
        // Mirador bundle. The lookup tries the full resolved code ("fr-FR"),
        // then the short prefix ("fr"); the first hit wins.
        $extras = $this->loadModuleLocale($config['language']);
        if ($extras) {
            if (!isset($config['i18n']) || !is_array($config['i18n'])) {
                $config['i18n'] = [];
            }
            $config['i18n']['resources'] = array_replace(
                $config['i18n']['resources'] ?? [],
                $extras
            );
        }

        $data = [];

        switch ($resourceName) {
            case 'items':
                $data = [
                    'windows' => [[
                        'manifestId' => $urlManifest,
                        'loadedManifest' => $urlManifest,
                    ]],
                ];
                $data = $this->appendConfigData($data);
                $config += $data;
                // TODO Site settings are not checked in page site settings (security only for v3 and v4).
                $configSet = $setting('mirador_config_item', '{}') ?: '{}';
                break;
            case 'item_sets':
            case 'multiple':
                $data = [
                    'windows' => [[
                        'manifestId' => $urlManifest,
                        'loadedManifest' => $urlManifest,
                    ]],
                ];
                if ($resourceName === 'item_sets') {
                    $data = $this->appendConfigData($data);
                }
                $config += $data;
                $configSet = $setting('mirador_config_collection', '{}') ?: '{}';
                break;
        }

        // This is js, not json, so no need to check quotes, commas, etc.
        // $config = array_replace_recursive($config, $configSet, $options);
        $configSet = trim($configSet);

        // The admin may forget to wrap config.
        if ($configSet && $configSet !== '{}' && mb_substr($configSet, 0, 1) !== '{') {
            $configSet = "{\n" . $configSet . "\n}";
        }

        if ($internalConfig) {
            $internalConfigAnnotation = <<<'JS'
                annotation: {
                    adapter: (canvasId) => window.miradorAnnotationServerAdapter(canvasId),
                }
                JS;
            $internalConfigWindow = <<<'JS'
                window: {
                    defaultSideBarPanel: 'annotations',
                    sideBarOpenByDefault: false,
                }
                JS;
            if ($configSet && $configSet !== '{}') {
                $hasAnnotation = strpos($configSet, 'annotation:') !== false
                    || strpos($configSet, '"annotation":') !== false
                    || strpos($configSet, "'annotation':") !== false;
                $hasWindow = strpos($configSet, 'window:') !== false
                    || strpos($configSet, '"window":') !== false
                    || strpos($configSet, "'window':") !== false;
                if ($hasAnnotation && $hasWindow) {
                    // Nothing to do.
                } elseif ($hasAnnotation) {
                    $configSet = "{\n$internalConfigWindow,\n" . mb_substr($configSet, 1);
                } elseif ($hasWindow) {
                    $configSet = "{\n$internalConfigAnnotation,\n" . mb_substr($configSet, 1);
                } else {
                    $configSet = "{\n$internalConfigAnnotation,\n$internalConfigWindow,\n" . mb_substr($configSet, 1);
                }
            } else {
                $configSet = "{\n$internalConfigAnnotation,\n$internalConfigWindow,\n}";
            }
        }

        if ($configSet && $configSet !== '{}') {
            if ($options) {
                $configJson = mb_substr(json_encode($config, 448), 0, -1)
                    . ",\n    "
                    . trim(mb_substr($configSet, 1, -1), ", \n\t\r")
                    . ",\n"
                    . mb_substr(json_encode($options, 448), 1);
            } else {
                $configJson = mb_substr(json_encode($config, 448), 0, -2)
                    . ",\n    "
                    . trim(mb_substr($configSet, 1));
            }
        } else {
            $config = array_replace_recursive($config, $options);
            $configJson = json_encode($config, 448);
        }

        return $view->partial('common/mirador', [
            'config' => $configJson,
            'viewerId' => $viewerId,
            'annotationEndpoint' => $annotationEndpoint,
        ]);
    }

    /**
     * Build the import map JSON for Mirador 4 ESM modules.
     *
     * The import map maps bare specifiers (e.g. "mirador") to local asset URLs,
     * so ES module imports resolve to files served by the module itself (no CDN).
     */
    protected function buildImportMap(array $miradorPlugins): string
    {
        $assetUrl = $this->view->plugin('assetUrl');
        $imports = [];

        // Core mirador.
        $imports['mirador'] = $assetUrl('vendor/mirador-esm/mirador.js', 'Mirador');

        // Selected plugins.
        $pluginsEsm = require dirname(__DIR__, 3) . '/data/plugins/plugins-esm.php';
        foreach ($miradorPlugins as $name) {
            if (isset($pluginsEsm[$name])) {
                $imports[$pluginsEsm[$name]['package']] = $assetUrl(
                    $pluginsEsm[$name]['entry'], 'Mirador'
                );
            }
        }

        return json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * Get a map of plugin keys to their npm package names.
     *
     * Used to pass plugin package names to the ESM init script so it can
     * dynamically import each selected plugin by its package specifier.
     */
    protected function getPluginPackageMap(array $miradorPlugins): array
    {
        $pluginsEsm = require dirname(__DIR__, 3) . '/data/plugins/plugins-esm.php';
        $map = [];
        foreach ($miradorPlugins as $name) {
            if (isset($pluginsEsm[$name]['package'])) {
                $map[$name] = $pluginsEsm[$name]['package'];
            }
        }
        return $map;
    }

    protected function appendConfigData(array $data): array
    {
        $view = $this->view;

        $setting = $this->isSite ? $view->plugin('siteSetting') : $view->plugin('setting');

        $number = $setting('mirador_preselected_items');
        if (empty($number)) {
            return $data;
        }

        switch ($this->resource->resourceName()) {
            case 'items':
                $itemSets = $this->resource->itemSets();
                if (!count($itemSets)) {
                    return $data;
                }
                $collection = reset($itemSets);
                break;
            case 'item_sets':
                $collection = $this->resource;
                break;
            default:
                return $data;
        }

        $site = $view->vars('site');
        $location = $site ? $site->title() : '';

        // Allows to get the url quickly.
        $baseManifest = $view->url('iiifserver/id', ['id' => '0'], ['force_canonical' => true]);
        $baseManifest = rtrim($baseManifest, '0');

        // The view api doesn't support "returnScalar", so use the api manager.
        $api = $this->resource->getServiceLocator()->get('Omeka\ApiManager');
        $ids = $api->search('items', ['item_set_id' => $collection->id(), 'limit' => $number, 'sort_by' => 'dcterms:title', 'sort_order' => 'asc'], ['returnScalar' => 'id'])->getContent();
        if ($this->version === '2') {
            foreach ($ids as $id) {
                $data[] = [
                    'manifestUri' => $baseManifest . $id . '/manifest',
                    'location' => $location,
                ];
            }
        } else {
            foreach ($ids as $id) {
                $data['manifests'][] = $baseManifest . $id . '/manifest';
            }
        }

        return $data;
    }

    /**
     * Pick the locale to forward to Mirador.
     *
     * Cascade:
     * - user setting (when logged in and set)
     * - site setting
     * - global setting
     * - default language in config (via translator).
     *
     * Does not use fallbackSetting() for compatibility.
     */
    protected function resolveLocale($setting): string
    {
        $view = $this->view;

        if ($view->identity()) {
            $userLocale = (string) $view->userSetting('locale');
            if ($userLocale) {
                return strtr($userLocale, ['_' => '-']);
            }
        }

        // May be site locale or main locale.
        $siteLocale = (string) $setting('locale');
        if ($siteLocale) {
            return strtr($siteLocale, ['_' => '-']);
        }

        $globalLocale = (string) $view->setting('locale');
        if ($globalLocale) {
            return strtr($globalLocale, ['_' => '-']);
        }

        // To get service locator from view helper is deprecated, but useful.
        $config = @$view->getHelperPluginManager()->getServiceLocator()
            ->get('Config');
        return strtr($config['translator']['locale'] ?? '', ['_' => '-']);
    }

    /**
     * Load a module-shipped i18next resource bundle for the given locale.
     *
     * Looks up modules/Mirador/asset/locales/<code>/translation.json in this
     * order: full locale ("fr-FR"), short prefix ("fr"). Returns the i18next
     * `resources` shape ready to be merged into the Mirador config, or an empty
     * array when no bundled translation matches.
     *
     * Used today to inject the Breton translation shipped with the module
     * (Mirador upstream does not bundle "br"); any extra locale dropped in the
     * same directory is picked up automatically.
     *
     * @return array<string,array{translation:array<string,string>}>
     */
    protected function loadModuleLocale(string $locale): array
    {
        $locale = trim($locale);
        if ($locale === '') {
            return [];
        }
        $candidates = [$locale];
        $short = strtok($locale, '-_');
        if ($short && $short !== $locale) {
            $candidates[] = $short;
        }
        $baseDir = dirname(__DIR__, 3) . '/asset/locales/';
        foreach ($candidates as $code) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/', $code)) {
                continue;
            }
            $path = $baseDir . $code . '/translation.json';
            if (!is_readable($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if ($raw === false || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || empty($decoded['translation'])) {
                continue;
            }
            return [$code => ['translation' => $decoded['translation']]];
        }
        return [];
    }
}
