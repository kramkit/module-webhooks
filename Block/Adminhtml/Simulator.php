<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

class Simulator extends Console
{
    /**
     * Return available events for generating synthetic samples.
     *
     * @return array<string, string>
     */
    public function getTopics(): array
    {
        return $this->management->topics();
    }

    /**
     * Check whether the current role may preview a sample from an existing order.
     *
     * @return bool
     */
    public function canSampleOrder(): bool
    {
        return $this->getAuthorization()->isAllowed('Magento_Sales::actions_view');
    }

    /**
     * Serialize the preview endpoint and simulator mode for the browser.
     *
     * @return string
     * @throws \JsonException
     */
    public function getSimulatorInit(): string
    {
        return json_encode(['KramKit_Webhooks/js/designer' => [
            'mode' => 'simulator',
            'previewUrl' => $this->getUrl('kkwebhooks/manage/preview', ['_query' => ['isAjax' => 1]]),
        ]], JSON_THROW_ON_ERROR);
    }
}
