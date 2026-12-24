<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Store\Model\ScopeInterface;

class Policy implements RequestStateInterface
{
    private ?array $rules = null;
    private array $sets = [];
    private array $last = [];

    public function __construct(
        private readonly RuleRepository $repository,
        private readonly Engine $engine,
        private readonly CheckoutContext $facts,
        private readonly PriceCurrencyInterface $currency,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function enabled(int $store): bool
    {
        return $this->config->isSetFlag('kramkit_restrictions/general/enabled', ScopeInterface::SCOPE_STORE, $store);
    }

    /** Returns only rejected codes, indexed by code with the deciding rule. */
    public function blocked(
        Quote $quote,
        string $type,
        array $codes,
        ?Address $address = null,
        ?string $shipping = null
    ): array {
        $store = (int)$quote->getStoreId();
        if (!$codes || !$this->enabled($store)) {
            return [];
        }
        $channel = $this->facts->channel();
        $lookup = $codes;
        if ($type === 'payment' && !$address && $quote->getIsMultiShipping()) {
            $lookup[] = 'free';
        }
        $index = $this->sets[$store][$type][$channel] ??= $this->select($quote, $type, $channel);
        // Cache one method set per scope, so arbitrary input cannot grow the cache without bound.
        $last = $this->last[$store][$type][$channel] ?? null;
        if (!$last || $last[0] !== $lookup) {
            $rules = $index->forCodes($lookup);
            $last = $this->last[$store][$type][$channel] = [$lookup, $rules, ...$this->fields($rules)];
        }
        [, $rules, $fields, $windows] = $last;
        if (!$rules) {
            return [];
        }
        $addresses = $address ? [$address] : $this->addresses($quote);
        $blocked = [];
        foreach ($addresses as $context) {
            if ($type === 'shipping' && $context->getAddressType() === Address::TYPE_BILLING) {
                continue;
            }
            $freeDelivery = $address === null && $type === 'payment' && $quote->getIsMultiShipping()
                && $context->getGrandTotal() !== null && $this->currency->round((float)$context->getGrandTotal()) == 0;
            $facts = $this->facts->build($quote, $context, $fields, $windows, $shipping);
            if (isset($fields['zone'])) {
                $facts['zones'] = $this->engine->zones($this->rules, $facts);
            }
            $denied = $this->engine->blockedMethods($rules, $facts, $freeDelivery ? ['free'] : $codes);
            foreach ($codes as $code) {
                if ($code !== '' && !isset($blocked[$code])) {
                    $rule = $denied[$freeDelivery ? 'free' : $code] ?? null;
                    if ($rule) {
                        $rule['_code'] = $code;
                        if (isset($fields['_items'])) {
                            $rule['_skus'] = $this->engine->matchingSkus($rule, $facts);
                        }
                        $blocked[$code] = $rule;
                    }
                }
            }
        }
        return $blocked;
    }

    public function assertAvailable(
        Quote $quote,
        string $type,
        string $code,
        ?Address $address = null,
        ?string $shipping = null
    ): void {
        if ($code === '') {
            return;
        }
        $denied = $this->blocked($quote, $type, [$code], $address, $shipping);
        if (isset($denied[$code])) {
            $message = $this->message($denied[$code], (int)$quote->getStoreId());
            throw new LocalizedException($message !== '' ? __('%1', $message) : ($type === 'shipping'
                ? __('This delivery option is unavailable. Please choose another shipping method.')
                : __('This payment option is unavailable. Please choose another payment method.')));
        }
    }

    public function hasNotices(Quote $quote, bool $includeUnavailable = false): bool
    {
        return $this->hasDisplayRules($quote, true, $includeUnavailable);
    }

    public function hasRateErrors(Quote $quote): bool
    {
        return $this->hasDisplayRules($quote, false, true);
    }

    private function hasDisplayRules(Quote $quote, bool $notices, bool $includeUnavailable): bool
    {
        $store = (int)$quote->getStoreId();
        if (!$this->enabled($store)) {
            return false;
        }
        $this->rules ??= $this->repository->all(true);
        $website = (int)$quote->getStore()->getWebsiteId();
        $channel = $this->facts->channel();
        $fallback = $includeUnavailable && $this->noDelivery($store) !== '';
        foreach ($this->rules as $rule) {
            $showError = $includeUnavailable && $rule['type'] === 'shipping'
                && ($fallback || ($rule['display'] ?? '') === 'unavailable');
            if (
                ($showError || ($notices && ($rule['display'] ?? '') === 'notice'))
                && (!$rule['stores'] || in_array($store, $rule['stores'], true))
                && (empty($rule['websites']) || in_array($website, $rule['websites'], true))
                && in_array($rule['channel'] ?? 'all', ['all', $channel], true)
            ) {
                return true;
            }
        }
        return false;
    }

    public function noDelivery(int $store): string
    {
        $message = trim(strip_tags((string)$this->config->getValue(
            'kramkit_restrictions/general/no_delivery',
            ScopeInterface::SCOPE_STORE,
            $store
        )));
        return $message === '0' ? '' : $message;
    }

    public function message(array $rule, int $storeId): string
    {
        $custom = $rule['messages'][$storeId] ?? $rule['message'] ?? '';
        if ($custom === '') {
            $custom = (string)$this->config->getValue(
                'kramkit_restrictions/general/' . $rule['type'] . '_message',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }
        $skus = array_slice($rule['_skus'] ?? [], 0, 5);
        return strtr(strip_tags($custom), [
            '{method}' => preg_replace('/[^a-zA-Z0-9_.: -]/', '', (string)($rule['_code'] ?? '')),
            '{products}' => $skus ? strip_tags(implode(', ', $skus)) : (string)__('items in this cart'),
        ]);
    }

    private function addresses(Quote $quote): array
    {
        if ($quote->isVirtual()) {
            return [$quote->getBillingAddress()];
        }
        if (!$quote->getIsMultiShipping()) {
            return [$quote->getShippingAddress()];
        }
        $addresses = $quote->getAllShippingAddresses();
        if ($quote->hasVirtualItems()) {
            $addresses[] = $quote->getBillingAddress();
        }
        return $addresses;
    }

    private function select(Quote $quote, string $type, string $channel): MethodIndex
    {
        $this->rules ??= $this->repository->all(true);
        $store = (int)$quote->getStoreId();
        $website = (int)$quote->getStore()->getWebsiteId();
        $matching = [];
        foreach ($this->rules as $rule) {
            if (
                $rule['type'] === $type && (!$rule['stores'] || in_array($store, $rule['stores'], true))
                && (empty($rule['websites']) || in_array($website, $rule['websites'], true))
                && in_array($rule['channel'] ?? 'all', ['all', $channel], true)
            ) {
                $matching[] = $rule;
            }
        }
        return new MethodIndex($matching);
    }

    private function fields(array $rules): array
    {
        $fields = $windows = [];
        foreach ($rules as $rule) {
            if (!empty($rule['skip_on']) || !empty($rule['activate_on'])) {
                $fields['sales_rule'] = true;
            }
            foreach ($rule['groups'] as $group) {
                if (($group['scope'] ?? 'cart') !== 'cart') {
                    $fields += ['_items' => true, 'line_qty' => true, 'line_total' => true, 'sku' => true];
                }
                foreach ($group['conditions'] as $condition) {
                    if ($condition['field'] === 'zone') {
                        $fields['region'] = true;
                    }
                    if (in_array($condition['field'], RuleValidator::HISTORY, true)) {
                        $windows[Engine::windowKey($condition)] = [
                            'days' => (int)($condition['days'] ?? 0),
                            'statuses' => !empty($condition['statuses']) ? explode(',', $condition['statuses']) : [],
                        ];
                    }
                    $fields[$condition['field']] = true;
                }
            }
        }
        return [$fields, $windows];
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->rules = null;
        $this->sets = $this->last = [];
    }
}
