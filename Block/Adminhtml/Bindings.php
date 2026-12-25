<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use Magento\Framework\Phrase;

class Bindings extends Console
{
    /**
     * Translate the capture modes.
     *
     * @return array<string, Phrase>
     */
    public function getCaptureModes(): array
    {
        return [
            'disabled' => __('Disabled'),
            'observe' => __('Observe Only'),
            'active' => __('Queue Deliveries'),
        ];
    }

    /**
     * Explain the last persisted result without showing event data.
     *
     * @param string|null $result
     * @return Phrase
     */
    public function resultLabel(?string $result): Phrase
    {
        return match ($result) {
            'queued' => __('Delivery queued'),
            'observed' => __('Projection observed'),
            'invalid_data' => __('Field or store validation failed'),
            'no_match' => __('No endpoint matched'),
            null, '' => __('No activity'),
            default => __('Unknown result'),
        };
    }

    /**
     * Format the projected synthetic data for display in the preview.
     *
     * @return string|null
     */
    public function getPreviewJson(): ?string
    {
        $preview = $this->getData('preview');
        if (!is_array($preview)) {
            return null;
        }
        $json = json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }

    /**
     * Build the capture page URL, optionally retaining the list filter and page.
     *
     * @param array $params
     * @param string $fragment
     * @return string
     */
    public function getBindingsUrl(array $params = [], string $fragment = 'event-bindings'): string
    {
        return $this->getUrl('kkwebhooks/manage/bindings', ['_query' => $params, '_fragment' => $fragment]);
    }
}
