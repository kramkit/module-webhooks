<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Block\Adminhtml\Bindings as BindingsBlock;
use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Native\Bindings as BindingService;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Bindings extends Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::bindings';

    private const MODES = ['disabled', 'observe', 'active'];
    private const MAX_SAMPLE_BYTES = 16384;
    private const FIELDS = ['event_name' => '', 'alias' => '', 'label' => '', 'store_path' => '', 'mapping' => ''];

    /**
     * Initialize the Magento event bindings page.
     *
     * @param Context $context
     * @param Management $management
     * @param BindingService $bindings
     */
    public function __construct(
        Context $context,
        Management $management,
        private readonly BindingService $bindings
    ) {
        parent::__construct($context, $management);
    }

    /**
     * List saved bindings and process authorized form submissions.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $filter = $this->getRequest()->getParam('capture_mode');
        $filters = [
            'capture_mode' => in_array($filter, self::MODES, true) ? $filter : '',
            'page' => max(1, $this->readId($this->getRequest()->getParam('page')) ?? 1),
        ];
        if (!$this->isSubmission()) {
            $draft = $this->readId($this->getRequest()->getParam('new')) === 1 ? self::FIELDS : null;
            return $this->page($filters, $draft);
        }

        $post = $this->postData();
        $request = $this->getRequest();
        $formKey = $post['form_key'] ?? null;
        if (!is_string($formKey) || $request->getParam('form_key') !== $formKey
            || !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));
            return $this->redirect($filters);
        }

        return match ($post['operation'] ?? null) {
            'create', 'preview' => $this->submitDraft($post, $filters),
            'mode' => $this->submitMode($post, $filters),
            default => $this->redirect($filters),
        };
    }

    /**
     * Preview synthetic data or create a new disabled binding.
     *
     * @param array $post
     * @param array $filters
     * @return Page|Redirect
     */
    private function submitDraft(#[\SensitiveParameter] array $post, array $filters): Page|Redirect
    {
        $input = array_intersect_key($post, self::FIELDS) + self::FIELDS;
        $draft = array_map(
            static fn (mixed $value): string => is_string($value) && strlen($value) <= 4096 ? $value : '',
            $input
        );
        $sample = $post['sample'] ?? '';
        $safeSample = is_string($sample) && strlen($sample) <= self::MAX_SAMPLE_BYTES;
        $preview = null;
        $error = null;
        try {
            if ($post['operation'] === 'create') {
                $this->bindings->create($input);
                $this->messageManager->addSuccessMessage(__('The Magento event binding was saved as disabled.'));
                return $this->redirect(['capture_mode' => 'disabled', 'page' => 1]);
            }
            if (!$safeSample || trim($sample) === '') {
                throw new LocalizedException(__('Enter a synthetic JSON object no larger than 16 KB.'));
            }
            $preview = $this->bindings->preview($input, $sample);
        } catch (LocalizedException $exception) {
            $error = $exception->getMessage();
        } catch (\Throwable) {
            $error = (string)__('The Magento event binding could not be processed.');
        }
        return $this->page($filters, $draft, $preview, $safeSample ? $sample : '', $error);
    }

    /**
     * Apply a capture mode to the exact reviewed revision.
     *
     * @param array $post
     * @param array $filters
     * @return Redirect
     */
    private function submitMode(array $post, array $filters): Redirect
    {
        try {
            $id = $this->readId($post['binding_id'] ?? null);
            $revision = $this->readId($post['revision'] ?? null);
            $mode = $post['mode'] ?? null;
            if (!$id || !$revision || !is_string($mode) || !in_array($mode, self::MODES, true)) {
                throw new LocalizedException(__('Choose a valid binding and capture mode.'));
            }
            if ($mode === 'active' && ($post['confirm'] ?? null) !== '1') {
                throw new LocalizedException(__('Confirm the reviewed fields before enabling queued delivery.'));
            }
            $this->bindings->setMode($id, $revision, $mode);
            $this->messageManager->addSuccessMessage(__('The Magento event capture mode was updated.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The Magento event capture mode could not be updated.'));
        }
        return $this->redirect($filters);
    }

    /**
     * Render the filtered list and an optional unsaved draft.
     *
     * @param array $filters
     * @param array|null $draft
     * @param array|null $preview
     * @param string $sample
     * @param string|null $error
     * @return Page
     */
    private function page(
        array $filters,
        ?array $draft = null,
        #[\SensitiveParameter] ?array $preview = null,
        #[\SensitiveParameter] string $sample = '',
        ?string $error = null
    ): Page {
        $rows = $this->bindings->all();
        if ($filters['capture_mode'] !== '') {
            $rows = array_filter($rows, static fn (array $row): bool => $row['mode'] === $filters['capture_mode']);
        }
        $pages = max(1, (int) ceil(count($rows) / BindingsBlock::PAGE_SIZE));
        $filters['page'] = min($pages, $filters['page']);
        $rows = array_slice($rows, ($filters['page'] - 1) * BindingsBlock::PAGE_SIZE, BindingsBlock::PAGE_SIZE);
        $page = $this->createPage(__('Magento Event Bindings'));
        $page->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $this->populate($page, 'bindings', [
            'bindings' => $rows, 'filters' => $filters, 'pages' => $pages,
            'draft' => $draft, 'sample' => $sample, 'preview' => $preview, 'error' => $error,
        ]);
        return $page;
    }

    /**
     * Return to the validated capture list view after a saved operation.
     *
     * @param array $filters
     * @return Redirect
     */
    private function redirect(array $filters): Redirect
    {
        return $this->resultRedirectFactory->create()->setPath('*/*/bindings', [
            '_query' => $filters, '_fragment' => 'event-bindings',
        ]);
    }
}
