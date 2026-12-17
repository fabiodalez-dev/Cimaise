<?php
declare(strict_types=1);

namespace CustomTemplatesPro\Extensions;

use CustomTemplatesPro\Services\PluginTranslationService;
use CustomTemplatesPro\Services\TemplateIntegrationService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions of the plugin: translations and template assets
 */
class PluginTranslationTwigExtension extends AbstractExtension
{
    private PluginTranslationService $translator;

    public function __construct(
        PluginTranslationService $translator,
        private readonly ?TemplateIntegrationService $integration = null
    ) {
        $this->translator = $translator;
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('plugin_trans', [$this, 'translate']),
            new TwigFunction('custom_template_css', fn (int $id, string $basePath = ''): string
                => $this->integration?->loadTemplateCSS($id, $basePath) ?? '', ['is_safe' => ['html']]),
            new TwigFunction('custom_template_js', fn (int $id, string $basePath = '', string $nonce = ''): string
                => $this->integration?->loadTemplateJS($id, $basePath, $nonce) ?? '', ['is_safe' => ['html']]),
        ];
    }

    public function translate(string $key, array $params = []): mixed
    {
        try {
            return $this->translator->get($key, $params);
        } catch (\Throwable $e) {
            return '[' . $key . ']';
        }
    }
}
