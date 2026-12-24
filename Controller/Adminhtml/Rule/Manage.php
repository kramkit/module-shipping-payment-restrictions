<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Controller\Adminhtml\Rule;

use KramKit\ShippingPaymentRestrictions\Model\CatalogAttributes;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use KramKit\ShippingPaymentRestrictions\Model\Simulator;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ShippingPaymentRestrictions::manage';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly Session $session,
        private readonly CatalogAttributes $catalog,
        private readonly CustomerFacts $customers,
        private readonly RuleRepository $rules,
        private readonly RuleValidator $validator,
        private readonly StoreManagerInterface $stores,
        private readonly Simulator $simulator,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $response = $this->json->create();
        try {
            $payload = $this->getRequest()->getPostValue('payload');
            if (!is_string($payload) || strlen($payload) > 300000) {
                throw new LocalizedException(__('Check the request size and format.'));
            }
            $input = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new LocalizedException(__('Check the request format.'));
            }
            $id = $input['id'] ?? 0;
            $revision = $input['revision'] ?? 0;
            if (!is_int($id) || $id < 0 || !is_int($revision) || $revision < 0) {
                throw new LocalizedException(__('Invalid rule ID or revision.'));
            }
            $operation = $input['operation'] ?? '';
            if (
                !is_string($operation)
                || (isset($input['rule']) && !is_array($input['rule']))
                || (isset($input['scenario']) && !is_array($input['scenario']))
                || (isset($input['selection']) && !is_array($input['selection']))
                || (isset($input['assignments']) && !is_array($input['assignments']))
            ) {
                throw new LocalizedException(__('Check the request format.'));
            }
            $data = match ($operation) {
                'options' => $this->options($input['field'] ?? null),
                'validate' => $this->validate($input['rule'] ?? [], $id),
                'save' => $this->save($input['rule'] ?? [], $id, $revision),
                'delete' => $this->remove($id, $revision),
                'bulk' => $this->bulk($input['selection'] ?? [], $input['status'] ?? null),
                'assign' => $this->assign($input['assignments'] ?? []),
                'history' => $this->rules->history($id),
                'simulate' => $this->simulator->compare(
                    $input['scenario'] ?? [],
                    $input['rule'] ?? null,
                    $id,
                    $revision ?: null
                ),
                default => throw new LocalizedException(__('Unknown rule operation.')),
            };
            return $response->setData(['ok' => true, 'data' => $data]);
        } catch (\JsonException) {
            return $response->setData(['ok' => false, 'message' => (string)__('Check the request format.')]);
        } catch (LocalizedException $error) {
            return $response->setData(['ok' => false, 'message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Restriction rule operation failed.', ['exception' => $error]);
            return $response->setData([
                'ok' => false,
                'message' => (string)__('Unable to process the rule. Check the request and Magento log.'),
            ]);
        }
    }

    private function save(array $input, int $id, int $revision): array
    {
        return $this->rules->save($this->normalize($input), $id, $revision, $this->adminId());
    }

    private function validate(array $input, int $id): array
    {
        $rule = $this->normalize($input);
        $this->rules->validate($rule, $id);
        return $rule;
    }

    private function normalize(array $input): array
    {
        $rule = $this->validator->validate($input, $this->catalog->labels() + $this->customers->labels());
        $storeIds = array_merge($rule['stores'] ?? [], array_keys($rule['messages'] ?? []));
        if ($storeIds && array_diff($storeIds, array_keys($this->stores->getStores()))) {
            throw new LocalizedException(__('Select existing store views for rule scopes and messages.'));
        }
        if (!empty($rule['websites']) && array_diff($rule['websites'], array_keys($this->stores->getWebsites()))) {
            throw new LocalizedException(__('Select existing websites.'));
        }
        return $rule;
    }

    private function options(mixed $field): array
    {
        if (!is_string($field)) {
            throw new LocalizedException(__('Choose an attribute to look up.'));
        }
        return str_starts_with($field, 'customer:')
            ? $this->customers->options($field)
            : $this->catalog->options($field);
    }

    private function bulk(mixed $selection, mixed $status): array
    {
        if (!is_array($selection) || !is_string($status)) {
            throw new LocalizedException(__('Select the rules and a bulk action.'));
        }
        if ($status === 'delete') {
            $this->authorizeDelete();
        }
        $this->rules->bulk($selection, $status, $this->adminId());
        return $this->rules->all();
    }

    private function assign(mixed $assignments): array
    {
        if (!is_array($assignments) || !array_is_list($assignments) || !$assignments) {
            throw new LocalizedException(__('Add at least one method assignment.'));
        }
        $definitions = [];
        $targets = ['shipping', 'category', 'sku', 'product_id', 'customer_group', 'customer_id', 'company_id'];
        foreach ($assignments as $assignment) {
            $field = $assignment['field'] ?? null;
            $type = $assignment['type'] ?? null;
            $value = $assignment['value'] ?? null;
            if (
                !in_array($field, $targets, true)
                || !in_array($type, ['shipping', 'payment'], true)
                || !is_string($value)
            ) {
                throw new LocalizedException(__('Choose a target, rule type, and values for every assignment.'));
            }
            if ($field === 'shipping' && $type !== 'payment') {
                throw new LocalizedException(__('A shipping method can be used to assign payment methods.'));
            }
            if (!in_array($field, ['shipping', 'sku'], true)) {
                $value = $this->assignmentIds($value, $field === 'customer_group');
            }
            $conditions = [['field' => $field, 'operator' => 'in', 'value' => $value]];
            if (in_array($field, ['customer_id', 'company_id'], true)) {
                $conditions = array_map(
                    static fn($id) => ['field' => $field, 'operator' => 'eq', 'value' => $id],
                    explode(',', $value)
                );
            }
            $label = $type === 'payment' ? __('Payment methods') : __('Shipping methods');
            $name = (string)__('%1 for %2 %3', $label, __(RuleValidator::FIELDS[$field]), trim($value));
            $definitions[] = $this->validator->validate([
                'name' => mb_substr($name, 0, 120, 'UTF-8'),
                'status' => 'preview',
                'type' => $type,
                'action' => 'only',
                'methods' => $assignment['methods'] ?? '',
                'groups' => [['match' => 'any', 'conditions' => $conditions]],
            ]);
        }
        $this->rules->createMany($definitions, $this->adminId());
        return $this->rules->all();
    }

    private function assignmentIds(string $value, bool $allowZero): string
    {
        $ids = [];
        foreach (explode(',', $value) as $token) {
            $token = trim($token);
            if (!ctype_digit($token) || (!$allowZero && (int)$token === 0) || (int)$token > 4294967295) {
                throw new LocalizedException(__('Use comma-separated IDs. Only customer groups accept zero.'));
            }
            $ids[(int)$token] = true;
        }
        return implode(',', array_keys($ids));
    }

    private function remove(int $id, int $revision): bool
    {
        $this->authorizeDelete();
        $this->rules->delete($id, $revision);
        return true;
    }

    private function authorizeDelete(): void
    {
        if (!$this->_authorization->isAllowed('KramKit_ShippingPaymentRestrictions::delete')) {
            throw new LocalizedException(__('Your role cannot delete rules.'));
        }
    }

    private function adminId(): int
    {
        return (int)$this->session->getUser()->getId();
    }
}
