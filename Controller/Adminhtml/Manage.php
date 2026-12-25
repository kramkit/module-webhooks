<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml;

use KramKit\Webhooks\Model\Management;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Phrase;

abstract class Manage extends Action
{
    /**
     * Initialize shared dependencies for the admin Webhooks actions.
     *
     * @param Context $context
     * @param Management $management
     */
    public function __construct(Context $context, protected readonly Management $management)
    {
        parent::__construct($context);
    }

    /**
     * Create a Webhooks admin page with the dashboard menu active.
     *
     * @param Phrase $title
     * @return Page
     */
    protected function createPage(Phrase $title): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_Webhooks::dashboard');
        $page->getConfig()->getTitle()->prepend((string)$title);

        return $page;
    }

    /**
     * Determine whether the current HTTP request is a POST submission.
     *
     * @return bool
     */
    protected function isSubmission(): bool
    {
        $request = $this->getRequest();
        return $request instanceof Http && $request->isPost();
    }

    /**
     * Pass action data to the named Webhooks template block.
     *
     * @param Page $page
     * @param string $name
     * @param array $values
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    protected function populate(Page $page, string $name, array $values): void
    {
        $block = $page->getLayout()->getBlock('kramkit.webhooks.' . $name);
        if (!$block instanceof \Magento\Backend\Block\Template) {
            throw new \Magento\Framework\Exception\LocalizedException(__('The webhook page is unavailable.'));
        }
        $block->addData($values);
    }

    /**
     * Read mutation parameters from the POST body only.
     *
     * @return array
     */
    protected function postData(): array
    {
        $request = $this->getRequest();
        return $request instanceof Http ? (array)$request->getPostValue() : [];
    }

    /**
     * Parse a non-negative identifier or return null for invalid request input.
     *
     * @param mixed $value
     * @return int|null
     */
    protected function readId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $id === false ? null : $id;
    }
}
