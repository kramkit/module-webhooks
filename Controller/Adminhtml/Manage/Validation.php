<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Validation\Gate;
use KramKit\Webhooks\Model\Validation\Rules;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Validation extends Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::validate';

    /**
     * Initialize the validation console action.
     *
     * @param Context $context
     * @param Management $management
     * @param Rules $rules
     * @param Gate $gate
     */
    public function __construct(
        Context $context,
        Management $management,
        private readonly Rules $rules,
        private readonly Gate $gate
    ) {
        parent::__construct($context, $management);
    }

    /**
     * Show validator settings and recent decisions, or handle an explicit POST operation.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        if ($this->isSubmission()) {
            return $this->submit();
        }

        $request = $this->getRequest();
        $rules = array_column($this->rules->all(), null, 'validator_id');
        $id = $this->readId($request->getParam('validator_id')) ?? 0;
        $historyId = $this->readId($request->getParam('history_id')) ?? 0;
        $historyId = isset($rules[$historyId]) ? $historyId : 0;
        $editor = $rules[$id] ?? null;
        if ($id > 0 && $editor === null) {
            $this->messageManager->addErrorMessage(__('The validation rule is unavailable.'));
        } elseif ($id === 0 && $this->readId($request->getParam('new')) === 1) {
            $editor = [
                'validator_id' => 0, 'revision' => 0, 'name' => '', 'event' => Rules::CART,
                'store_id' => 0, 'position' => 1, 'mode' => 'disabled', 'sku_prefix' => '',
                'timeout_ms' => 800, 'host' => '', 'change_field' => '', 'route_codes' => '',
            ];
        }

        $page = $this->createPage(__('Webhook Validation'));
        $this->populate($page, 'validation', [
            'rules' => $rules, 'editor' => $editor, 'history_id' => $historyId,
            'history' => $this->rules->history($historyId), 'bypassed' => $this->rules->bypassed(),
        ]);
        return $page;
    }

    /**
     * Save settings or disable a revision using a validated form key and POST fields.
     *
     * @return Redirect
     */
    private function submit(): Redirect
    {
        $post = $this->postData();
        $redirect = $this->resultRedirectFactory->create();
        $request = $this->getRequest();
        $formKey = $post['form_key'] ?? null;
        if (!is_string($formKey) || $request->getParam('form_key') !== $formKey
            || !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));
            return $redirect->setPath('*/*/validation');
        }

        $id = $this->readId($post['validator_id'] ?? null);
        $revision = $this->readId($post['revision'] ?? null);
        $operation = $post['operation'] ?? '';
        $returnParams = ['_fragment' => 'validation-rules'];
        try {
            if ($operation === 'save' && $id !== null && $revision !== null) {
                $returnParams = $id === 0 ? ['new' => 1] : ['validator_id' => $id];
                if (!$this->_authorization->isAllowed('KramKit_Webhooks::modify')) {
                    $current = $id ? array_column($this->rules->all(), null, 'validator_id')[$id] ?? [] : [];
                    if (!empty($current['change_field']) || !empty($post['change_field'])) {
                        throw new LocalizedException(__('You do not have permission to configure checkout changes.'));
                    }
                }
                $this->rules->save(array_intersect_key($post, array_flip([
                    'validator_id', 'revision', 'name', 'event', 'mode', 'store_id', 'position', 'timeout_ms',
                    'sku_prefix', 'url', 'secret', 'bearer', 'clear_bearer', 'change_field', 'route_codes',
                ])));
                $this->messageManager->addSuccessMessage(__('The validation rule was saved.'));
                $returnParams = ['_fragment' => 'validation-rules'];
            } elseif ($operation === 'test' && $id > 0 && $revision > 0) {
                $result = $this->gate->test($id, $revision);
                $returnParams = ['history_id' => $id, '_fragment' => 'validation-decisions'];
                if ($result === 'test_error') {
                    $this->messageManager->addErrorMessage(__('Test failed. Review the decision reason below.'));
                } else {
                    $this->messageManager->addSuccessMessage(
                        match ($result) {
                            'test_allow' => __('Test approved. The rule remains disabled.'),
                            'test_modify' => __('The signed change passed validation. No cart or order was changed.'),
                            default => __('The receiver denied the synthetic request. The rule remains disabled.'),
                        }
                    );
                }
            } elseif ($operation === 'disable' && $id > 0 && $revision > 0 && $revision < 4294967295) {
                $this->rules->disable($id, $revision);
                $this->messageManager->addSuccessMessage(__('The validation rule was disabled.'));
            } else {
                throw new LocalizedException(__('Choose a valid validation rule and operation.'));
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The validation operation could not be completed.'));
        }
        return $redirect->setPath('*/*/validation', $returnParams);
    }
}
