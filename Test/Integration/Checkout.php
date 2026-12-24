<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use KramKit\ShippingPaymentRestrictions\Model\ShopperNotices;
use KramKit\ShippingPaymentRestrictions\Plugin\HyvaShipping;
use KramKit\ShippingPaymentRestrictions\Plugin\Rates;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Checkout\Block\QuoteShortcutButtons;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\ItemRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\SourceSelectionServiceInterface;
use Magento\Paypal\Block\Express\InContext\Minicart\SmartButton;
use Magento\Paypal\Block\Express\Shortcut;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ShippingMethodManagement;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (($argv[1] ?? '') !== '--isolated' || empty($argv[2])) {
    throw new InvalidArgumentException('On an isolated store supply --isolated SIMPLE-SKU [store ID].');
}

require 'app/bootstrap.php';

/** Stop at the placement boundary. Never place an order or submit a payment. */
$reached = new RuntimeException('Reached the placement boundary.');
$probe = new class ($reached) implements OrderManagementInterface {
    public function __construct(private readonly RuntimeException $stop)
    {
    }

    public function place(OrderInterface $order)
    {
        throw $this->stop;
    }

    public function cancel($id)
    {
        throw new LogicException();
    }
    public function getCommentsList($id)
    {
        throw new LogicException();
    }
    public function addComment($id, OrderStatusHistoryInterface $statusHistory)
    {
        throw new LogicException();
    }
    public function notify($id)
    {
        throw new LogicException();
    }
    public function getStatus($id)
    {
        throw new LogicException();
    }
    public function hold($id)
    {
        throw new LogicException();
    }
    public function unHold($id)
    {
        throw new LogicException();
    }
};

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)($argv[3] ?? 1));
$store = $stores->getStore();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$repository = $om->get(RuleRepository::class);
$validator = $om->get(RuleValidator::class);
$policy = $om->get(Policy::class);
$carts = $om->get(CartRepositoryInterface::class);
$payments = $om->get(MethodList::class);
$events = $om->get(ManagerInterface::class);
$methods = $om->get(ShippingMethodManagement::class);
$placement = $om->create(QuoteManagement::class, ['orderManagement' => $probe]);
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Failed check: ' . $label);
    }
    fwrite(STDOUT, 'OK ' . $label . PHP_EOL);
};
$denied = static function (callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (LocalizedException $error) {
        if (!str_contains($error->getMessage(), $message)) {
            throw $error;
        }
        $check(true, $message);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
};
$check(!$repository->all(true) && $policy->enabled((int)$store->getId()), 'clean test store with enforcement enabled');
$check((new ReflectionProperty(QuoteManagement::class, 'orderManagement'))->getValue($placement)
    === $probe, 'order placement replaced with an offline probe');
$fixture = 'Integration ' . bin2hex(random_bytes(6));
$addressData = [
    'country_id' => 'US', 'region_id' => 12, 'region' => 'California', 'postcode' => '94105',
    'city' => 'San Francisco', 'street' => ['100 Test Street'], 'firstname' => 'Jean', 'lastname' => 'Example',
    'telephone' => '5550100', 'email' => 'checkout@example.test',
];
$addRule = static function (array $data) use ($validator, $repository, $policy, $fixture): array {
    $rule = $validator->validate($data + [
        'name' => $fixture, 'status' => 'active', 'priority' => 100, 'action' => 'block',
    ]);
    $saved = $repository->save($rule, 0, 0, 0);
    $policy->_resetState();
    return $saved;
};
$db->beginTransaction();
try {
    $product = $om->get(ProductRepositoryInterface::class)->get($argv[2], false, $store->getId());
    $quote = $om->create(Quote::class);
    $quote->setStore($store)->setIsActive(true)->setCustomerIsGuest(true)->setCustomerGroupId(0)
        ->setCustomerEmail($addressData['email'])->setCheckoutMethod('guest');
    $item = $quote->addProduct($product, 1);
    if (is_string($item)) {
        throw new RuntimeException($item);
    }
    $quote->getBillingAddress()->addData($addressData);
    $quote->getShippingAddress()->addData($addressData)->setCollectShippingRates(true);
    $quote->collectTotals();
    $carts->save($quote);
    $id = (int)$quote->getId();
    $quote = $carts->getActive($id);
    $address = $quote->getShippingAddress();
    $code = 'flatrate_flatrate';
    $address->setShippingMethod($code)->setCollectShippingRates(true);
    $quote->setTotalsCollectedFlag(false)->collectTotals();
    $quote->getPayment()->setMethod('checkmo');
    $hasPayment = static fn() => in_array('checkmo', array_map(
        static fn($m) => $m->getCode(),
        $payments->getAvailableMethods($quote)
    ), true);
    $check((bool)$address->getShippingRateByCode($code) && $hasPayment(), 'native flat rate and checkmo');
    $shipping = [
        'type' => 'shipping', 'methods' => 'flatrate_*', 'message' => 'Choose a different carrier.',
        'groups' => [['match' => 'all', 'conditions' => [
            ['field' => 'country', 'operator' => 'in', 'value' => 'US'],
            ['field' => 'postcode', 'operator' => 'in', 'value' => '94000..94999'],
            ['field' => 'sku', 'operator' => 'in', 'value' => $argv[2]],
            ['field' => 'qty', 'operator' => 'gte', 'value' => '1'],
        ]]],
    ];
    $preview = $addRule(['status' => 'preview'] + $shipping);
    $check(isset($address->getGroupedAllShippingRates()['flatrate']), 'preview does not hide native rates');
    $active = $addRule($shipping);
    $check(!isset($address->getGroupedAllShippingRates()['flatrate']), 'grouped rate filtered');
    $check(!$address->getShippingRateByCode($code), 'saved rate lookup rejected');
    $codes = array_map(static fn($r) => $r->getCode(), $address->getAllShippingRates());
    $check(!in_array($code, $codes, true), 'flat rate list filtered');
    $address->setPostcode('90210');
    $check(isset($address->getGroupedAllShippingRates()['flatrate']), 'address change restores rate');
    $address->setPostcode('94105');
    $order = $om->create(Order::class);
    $order->setShippingMethod($code)->setPayment($om->create(Order\Payment::class)->setMethod('checkmo'));
    $submit = static fn() => $events->dispatch(
        'sales_model_service_quote_submit_before',
        ['quote' => $quote, 'order' => $order]
    );
    $denied($submit, $shipping['message']);
    $denied(static fn() => $events->dispatch('checkout_type_multishipping_create_orders_single', [
        'quote' => $quote, 'order' => $order, 'address' => $address,
    ]), $shipping['message']);
    $repository->delete($active['id'], 1);
    $policy->_resetState();
    $address->setShippingMethod($code)->setCollectShippingRates(true);
    $quote->setTotalsCollectedFlag(false)->collectTotals();

    $nativeRate = $address->getShippingRateByCode($code);
    $storeReason = 'Choose a different carrier for the Zürich test store.';
    $unavailable = $addRule([
        'display' => 'unavailable', 'messages' => [(int)$store->getId() => $storeReason],
    ] + $shipping);
    $displayedRate = $address->getGroupedAllShippingRates()['flatrate'][0] ?? null;
    $check(
        $nativeRate && $displayedRate && $displayedRate !== $nativeRate
            && $displayedRate->getErrorMessage() === $storeReason && (float)$displayedRate->getPrice() === 0.0
            && !$nativeRate->getErrorMessage(),
        'unavailable mode copies the grouped rate with the store message and leaves the native rate untouched'
    );
    $check(!$address->getShippingRateByCode($code), 'unavailable rate cannot be selected by code');
    $notices = $om->get(ShopperNotices::class);
    $check($notices->getMessages($quote) === null, 'native error rows do not duplicate the notice');
    $check($notices->getMessages($quote, [], true) === [$storeReason], 'checkout fallback for hidden error rows');
    $denied($submit, $storeReason);
    $session = $om->get(CheckoutSession::class);
    $check(!$session->getQuoteId(), 'isolated address editor session');
    $session->replaceQuote($quote);
    try {
        $editor = $om->get(HyvaShipping::class);
        $component = (object)['method' => $code];
        $editor->beforeEvaluateCompletion($component);
        $check($component->method === null, 'blocked method cannot complete the delivery step');
        $edit = static fn($postcode) => $quote->setShippingAddress($address->setPostcode($postcode));
        $editor->aroundSave($component, $edit, '90210');
        $check($address->getShippingMethod() === $code, 'address editor preserves an eligible choice');
        $editor->aroundSave($component, $edit, '94105');
        $check(!$address->getShippingMethod() && !$quote->getTotalsCollectedFlag(), 'address editor clears stale rate');
        $address->setShippingMethod($code);
        $edit('94105');
        $check($address->getShippingMethod() === $code, 'ordinary address assignment remains untouched');
    } finally {
        $session->clearQuote();
    }
    $address->setPostcode('90210');
    $check($address->getShippingRateByCode($code) === $nativeRate, 'unmatched quote keeps its native rate');
    $address->setPostcode($addressData['postcode']);
    $repository->delete($unavailable['id'], $unavailable['revision']);
    $policy->_resetState();

    $nativeGroups = $address->getGroupedAllShippingRates();
    $offline = $addRule(['methods' => '*', 'display' => 'unavailable'] + $shipping);
    $config = $om->create(MutableScopeConfigInterface::class);
    $fallback = 'No delivery to this destination.';
    $config->setValue(
        'kramkit_restrictions/general/no_delivery',
        '<b>' . $fallback . '</b>',
        ScopeInterface::SCOPE_STORE,
        (int)$store->getId()
    );
    $configured = $om->create(Policy::class, ['config' => $config]);
    $groups = (new Rates($configured))->afterGetGroupedAllShippingRates($address, $nativeGroups);
    $errors = array_merge(...array_values($groups));
    $check(
        count($errors) === 1 && $errors[0]->getErrorMessage() === $fallback && !$nativeRate->getErrorMessage(),
        'all restricted carriers collapse to one plain-text explanation without changing stored rates'
    );
    $fallbackNotices = $om->create(ShopperNotices::class, ['policy' => $configured]);
    $check(
        $fallbackNotices->getMessages($quote, [], true) === [$fallback],
        'checkout with hidden error rows receives the same all-carriers explanation'
    );
    $repository->delete($offline['id'], $offline['revision']);
    $policy->_resetState();
    $none = $addRule(['type' => 'payment', 'methods' => '*']);
    $check(!$payments->getAvailableMethods($quote), 'blocking all payments never invents a fallback payment');
    $repository->delete($none['id'], $none['revision']);
    $policy->_resetState();
    $check($notices->getMessages($quote) === null, 'cart omits shopper notices without an active opt-in rule');
    $noticePostcode = [['match' => 'all', 'conditions' => [
        ['field' => 'postcode', 'operator' => 'in', 'value' => '90210'],
    ]]];
    $shippingNotice = $addRule([
        'type' => 'shipping', 'methods' => $code, 'display' => 'notice', 'groups' => $noticePostcode,
        'message' => 'Choose another delivery option.',
    ]);
    $paymentNotice = $addRule([
        'type' => 'payment', 'methods' => 'checkmo', 'display' => 'notice', 'groups' => $noticePostcode,
        'message' => 'Choose another payment method.',
        'messages' => [(int)$store->getId() => 'Choose another payment method for Zürich & Basel.'],
    ]);
    $check($notices->getMessages($quote) === [], 'notice rules stay silent for a nonmatching quote');
    $projected = $notices->getMessages($quote, ['shipping' => ['country_id' => 'US', 'postcode' => '90210']]);
    $check(
        $projected === ['Choose another payment method for Zürich & Basel.', 'Choose another delivery option.'],
        'shopper estimate returns only the applicable plain-text store notices'
    );
    $check(
        $address->getPostcode() === $addressData['postcode'] && $notices->getMessages($quote) === [],
        'shopper estimates leave the active quote address unchanged'
    );
    foreach ([$shippingNotice, $paymentNotice] as $notice) {
        $repository->delete($notice['id'], $notice['revision']);
    }
    $policy->_resetState();

    if ($om->get(ModuleManager::class)->isEnabled('Magento_Paypal')) {
        $request = $om->get(Http::class);
        $session = $om->get(CheckoutSession::class);
        $check(!$session->getQuoteId(), 'isolated checkout session for native shortcut registration');
        $originalRoute = [$request->getRouteName(), $request->getModuleName(), $request->getControllerName(),
            $request->getActionName()];
        $request->setRouteName('checkout')->setControllerName('cart')->setActionName('index');
        $session->replaceQuote($quote);
        $express = $addRule([
            'message' => 'Express checkout unavailable.',
            'type' => 'payment', 'methods' => 'paypal_express,payflow_express,braintree_paypal_credit,'
                . 'payment_services_paypal_smart_buttons,payment_services_paypal_google_pay,braintree_applepay',
            'groups' => [['match' => 'all', 'conditions' => [
                ['field' => 'postcode', 'operator' => 'in', 'value' => $addressData['postcode']],
            ]]],
        ]);
        try {
            // Register blocks without rendering them or starting a provider checkout.
            $payPal = $om->create(Shortcut::class);
            $payflow = $om->create('Magento\Paypal\Block\PayflowExpress\Shortcut');
            $smart = $om->create(SmartButton::class);
            $registered = new ReflectionProperty(QuoteShortcutButtons::class, '_shortcuts');
            $cartShortcuts = $om->create(QuoteShortcutButtons::class);
            foreach ([$payPal, $payflow, $smart] as $shortcut) {
                $cartShortcuts->addShortcut($shortcut);
            }
            $check($registered->getValue($cartShortcuts) === [], 'blocked PayPal and Payflow shortcuts are omitted');

            $start = $om->get(\KramKit\ShippingPaymentRestrictions\Plugin\ExpressStart::class);
            $denied(static fn() => $start->aroundStart(
                $payPal,
                static fn() => $quote->reserveOrderId()
            ), 'Express checkout unavailable.');
            $wallets = $om->get(\KramKit\ShippingPaymentRestrictions\Plugin\CartWallets::class);
            if ($om->get(ModuleManager::class)->isEnabled('Magento_PaymentServicesPaypal')) {
                $buttons = $om->create('Magento\PaymentServicesPaypal\Block\SmartButtonsCart');
                $orders = $om->get(\KramKit\ShippingPaymentRestrictions\Plugin\PaymentServicesStart::class);
                $helper = $om->get('Magento\PaymentServicesPaypal\Helper\OrderHelper');
                $reservation = $quote->getReservedOrderId();
                $reserve = static fn() => $helper->reserveAndGetOrderIncrementId($quote);
                $denied(
                    static fn() => $orders->aroundCreatePayPalOrder($buttons, $reserve, 'googlepay'),
                    'Express checkout unavailable.'
                );
                $denied(
                    static fn() => $orders->aroundCreate(
                        $buttons,
                        $reserve,
                        'payment_services_paypal_apple_pay',
                        'paypal'
                    ),
                    'Express checkout unavailable.'
                );
                $check(
                    $quote->getReservedOrderId() === $reservation,
                    'payment service guard runs before the native reservation helper changes the quote'
                );
                $check(
                    !$wallets->afterIsLocationEnabled($buttons, true, 'cart')
                    && !$wallets->afterIsGooglePayLocationEnabled($buttons, true, 'cart')
                    && $wallets->afterIsApplePayLocationEnabled($buttons, true, 'cart')
                    && !$wallets->afterIsApplePayLocationEnabled($buttons, false, 'cart')
                    && $wallets->afterIsLocationEnabled($buttons, true, 'minicart'),
                    'payment service wallet visibility respects individual codes and native availability'
                );
            }
            if ($om->get(ModuleManager::class)->isEnabled('PayPal_Braintree')) {
                $apple = $om->create('PayPal\Braintree\Block\ApplePay\Shortcut\Button');
                $google = $om->create('PayPal\Braintree\Block\GooglePay\Shortcut\Button');
                $paypalWallet = $om->create('PayPal\Braintree\Block\Paypal\Button');
                $check(
                    !$wallets->afterShowPayPalButton($paypalWallet, true, 'credit', 'cart')
                    && $wallets->afterShowPayPalButton($paypalWallet, true, 'paypal', 'cart')
                    && $wallets->afterShowPayPalButton($paypalWallet, true, 'paylater', 'cart'),
                    'PayPal funding choices in a shared block retain their own availability'
                );
                $check(
                    $wallets->aroundToHtml($apple, static fn() => 'apple') === ''
                    && $wallets->aroundToHtml($google, static fn() => 'google') === 'google',
                    'Braintree shortcuts are filtered individually before rendering'
                );
            }

            $address->setPostcode('90210');
            $cartShortcuts->addShortcut($payPal);
            $check($registered->getValue($cartShortcuts) === [$payPal], 'unmatched cart keeps its PayPal shortcut');
            $address->setPostcode($addressData['postcode']);

            $request->setRouteName('catalog')->setControllerName('product')->setActionName('view');
            $productShortcuts = $om->create(QuoteShortcutButtons::class);
            $productShortcuts->addShortcut($payPal);
            $check($registered->getValue($productShortcuts) === [$payPal], 'other pages keep native shortcuts');
        } finally {
            $address->setPostcode($addressData['postcode']);
            $request->setRouteName($originalRoute[0])->setModuleName($originalRoute[1])
                ->setControllerName($originalRoute[2])->setActionName($originalRoute[3]);
            $session->clearQuote();
            $repository->delete($express['id'], $express['revision']);
            $policy->_resetState();
        }
    } else {
        fwrite(STDOUT, 'SKIP native shortcuts: Magento_Paypal is disabled.' . PHP_EOL);
    }

    $cartMembership = $om->get(\KramKit\ShippingPaymentRestrictions\Model\QuoteFacts::class)->build(
        $quote,
        $address,
        ['_items' => true, 'catalog_rule' => true]
    );
    $check(
        is_array($cartMembership['items'][0]['catalog_rule'] ?? null),
        'catalog promotion index is readable for product-level conditions'
    );
    $nativeCharge = (float)$address->getBaseShippingAmount();
    $nativeTotal = (float)$quote->getBaseGrandTotal();
    $chargeRule = $addRule([
        'type' => 'shipping', 'methods' => $code,
        'groups' => [['match' => 'all', 'conditions' => [
            ['field' => 'taxed_discounted', 'operator' => 'gte', 'value' => '99999'],
        ]]],
    ]);
    $address->setBaseTaxAmount(99999);
    $check(!$address->getShippingRateByCode($code), 'prior totals would restrict the selected service');
    $assignment = $om->create(\Magento\Quote\Api\Data\ShippingAssignmentInterface::class);
    $selection = $om->create(\Magento\Quote\Api\Data\ShippingInterface::class);
    $selection->setAddress($address);
    $selection->setMethod($code);
    $assignment->setShipping($selection);
    $assignment->setItems($address->getAllItems());
    $bill = $om->create(Quote\Address\Total::class);
    $om->get(Quote\Address\Total\Shipping::class)->collect($quote, $assignment, $bill);
    $check(
        (float)$bill->getBaseShippingAmount() === $nativeCharge && !$address->getShippingRateByCode($code),
        'native shipping collector retains the price without re-enabling the restricted option'
    );
    $address->setShippingMethod($code)->setCollectShippingRates(true);
    $quote->setTotalsCollectedFlag(false)->collectTotals();
    $check(
        $nativeCharge > 0 && $address->getShippingRateByCode($code)
        && (float)$address->getBaseShippingAmount() === $nativeCharge
        && (float)$quote->getBaseGrandTotal() === $nativeTotal,
        'a stale restriction cannot erase the native delivery charge during totals collection'
    );
    $repository->delete($chargeRule['id'], $chargeRule['revision']);
    $policy->_resetState();

    $algorithm = $om->get(ScopeConfigInterface::class)->getValue(
        'kramkit_restrictions/general/algorithm',
        ScopeInterface::SCOPE_STORE,
        $store->getId()
    );
    $check(!$algorithm || $algorithm === 'priority', 'isolated test uses the offline priority source algorithm');
    $stock = $om->get(StockResolverInterface::class)
        ->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode());
    $stockId = (int)$stock->getStockId();
    $sku = (string)$product->getSku();
    $line = $om->get(ItemRequestInterfaceFactory::class)->create(['sku' => $sku, 'qty' => 1.0]);
    $inventory = $om->get(InventoryRequestInterfaceFactory::class)->create(['stockId' => $stockId, 'items' => [$line]]);
    $selections = $om->get(SourceSelectionServiceInterface::class)->execute($inventory, 'priority');
    $source = null;
    foreach ($selections->getSourceSelectionItems() as $selection) {
        if ($selection->getQtyToDeduct() > 0) {
            $source = $selection->getSourceCode();
            break;
        }
    }
    $check(is_string($source) && $source !== '', 'fixture has a native source with available stock');

    $inventoryRule = $addRule([
        'type' => 'shipping', 'methods' => $code,
        'groups' => [
            ['match' => 'all', 'conditions' => [['field' => 'source', 'operator' => 'in', 'value' => $source]]],
            ['scope' => 'any_item', 'match' => 'all', 'conditions' => [
                ['field' => 'sku', 'operator' => 'in', 'value' => $sku],
                ['field' => 'line_qty', 'operator' => 'eq', 'value' => '1'],
            ]],
        ],
    ]);
    $matched = $policy->blocked($quote, 'shipping', [$code], $address);
    $check(($matched[$code]['id'] ?? null) === $inventoryRule['id'], 'native source and product row restrict delivery');
    $repository->delete($inventoryRule['id'], $inventoryRule['revision']);
    $policy->_resetState();

    $stockData = $om->get(GetStockItemDataInterface::class)->execute($sku, $stockId);
    $indexedQty = $stockData[GetStockItemDataInterface::QUANTITY] ?? null;
    $check(is_numeric($indexedQty), 'fixture has a native indexed stock quantity');
    $reservations = $om->get(GetReservationsQuantityInterface::class)->execute($sku, $stockId);
    $availableQty = max(0.0, round((float)$indexedQty + $reservations, 4));
    $probeQty = floor($availableQty) + 2;
    $stockConfig = $om->get(GetStockItemConfigurationInterface::class)->execute($sku, $stockId);
    $backordersAllowed = $stockConfig->isManageStock()
        && $stockConfig->getBackorders() !== StockItemConfigurationInterface::BACKORDERS_NO;
    $expectedBackorder = $backordersAllowed ? round($probeQty - $availableQty, 4) : 0.0;
    $backorderRule = $addRule([
        'type' => 'shipping', 'methods' => $code,
        'groups' => [['scope' => 'any_item', 'match' => 'all', 'conditions' => [
            ['field' => 'sku', 'operator' => 'in', 'value' => $sku],
            ['field' => 'line_qty', 'operator' => 'eq', 'value' => (string)$probeQty],
            ['field' => 'backorder_qty', 'operator' => 'eq', 'value' => number_format($expectedBackorder, 4, '.', '')],
        ]]],
    ]);
    $quoteItems = $quote->getAllVisibleItems();
    $quoteItem = reset($quoteItems);
    $check($quoteItem && $quoteItem->getProduct()->getSku() === $sku, 'stock fixture uses the native quote product');
    $originalQty = $quoteItem->getQty();
    $check(!$policy->blocked($quote, 'shipping', [$code], $address), 'unmatched quantity leaves delivery alone');
    try {
        $quoteItem->setData('qty', $probeQty);
        $matched = $policy->blocked($quote, 'shipping', [$code], $address);
        $check(
            ($matched[$code]['id'] ?? null) === $backorderRule['id'],
            $backordersAllowed
                ? 'product group matches backorders computed from native indexed stock and reservations'
                : 'product group respects native stock configuration with backorders disabled'
        );
    } finally {
        $quoteItem->setData('qty', $originalQty);
        $repository->delete($backorderRule['id'], $backorderRule['revision']);
        $policy->_resetState();
    }

    $check($hasPayment(), 'payment available before restriction');
    $payment = $addRule([
        'type' => 'payment', 'methods' => 'checkmo', 'message' => 'Select a different payment.',
        'groups' => [['match' => 'all', 'conditions' => [
            ['field' => 'shipping', 'operator' => 'in', 'value' => $code],
            ['field' => 'subtotal', 'operator' => 'gt', 'value' => '0'],
            ['field' => 'customer_group', 'operator' => 'in', 'value' => '0'],
        ]]],
    ]);
    $check(!$hasPayment(), 'payment hidden for selected carrier');
    $denied(static fn() => $quote->getPayment()->importData(['method' => 'checkmo']), $payment['message']);
    $denied($submit, $payment['message']);
    $denied(static fn() => $placement->submit($quote), $payment['message']);
    $exception = $addRule(['type' => 'payment', 'action' => 'allow', 'methods' => 'checkmo', 'priority' => 1]);
    $check($hasPayment(), 'higher priority exception preserves native method');
    try {
        $placement->submit($quote);
        throw new RuntimeException('Placement probe was bypassed.');
    } catch (RuntimeException $error) {
        if ($error !== $reached) {
            throw $error;
        }
        $check(true, 'permitted quote reached placement probe without creating an order');
    }
    $virtual = $om->create(Quote::class)->setStore($store);
    $virtualItem = $om->create(Quote\Item::class);
    $virtualProduct = $om->create(\Magento\Catalog\Model\Product::class);
    $virtualProduct->setTypeId('virtual')->setSku('VIRTUAL-TEST')->setIsVirtual(true);
    $virtualItem->setQuote($virtual)->setProduct($virtualProduct)->setQty(1);
    $virtual->addItem($virtualItem);
    $virtual->getBillingAddress()->addData($addressData);
    $virtualBlock = $addRule([
        'type' => 'payment', 'methods' => 'banktransfer', 'message' => 'Virtual payment unavailable.',
        'groups' => [['match' => 'all', 'conditions' => [
            ['field' => 'country', 'operator' => 'in', 'value' => 'US'],
            ['field' => 'virtual', 'operator' => 'in', 'value' => 'yes'],
        ]]],
    ]);
    $check($virtual->isVirtual(), 'virtual cart fixture');
    $denied(static fn() => $policy->assertAvailable($virtual, 'payment', 'banktransfer'), $virtualBlock['message']);
    $addRule($shipping);
    $check(!$policy->blocked($virtual, 'shipping', [$code]), 'virtual cart skips shipping restrictions');
    $totals = $om->get(\Magento\Checkout\Model\TotalsInformationManagement::class);
    $estimate = $om->create(\Magento\Checkout\Api\Data\TotalsInformationInterface::class);
    $estimate->setShippingCarrierCode('flatrate');
    $estimate->setShippingMethodCode('flatrate');
    $estimate->setAddress($om->create(Quote\Address::class)->addData($addressData));
    $denied(static fn() => $totals->calculate($id, $estimate), $shipping['message']);
    $denied(static fn() => $methods->set($id, 'flatrate', 'flatrate'), $shipping['message']);
    $info = $om->create(ShippingInformationInterface::class);
    $incoming = $om->create(Quote\Address::class)->addData($addressData);
    $info->setShippingAddress($incoming)
        ->setShippingCarrierCode('flatrate')
        ->setShippingMethodCode('flatrate');
    $denied(static fn() => $om->get(ShippingInformationManagementInterface::class)
        ->saveAddressInformation($id, $info), $shipping['message']);
} finally {
    $db->rollBack();
    $policy->_resetState();
    $check(!$db->fetchOne($db->select()->from($resource->getTableName('kramkit_restriction_rule'), 'id')
        ->where('name = ?', $fixture)), 'temporary rules rolled back');
    if (isset($id)) {
        $check(!$db->fetchOne($db->select()->from($resource->getTableName('quote'), 'entity_id')
            ->where('entity_id = ?', $id)), 'temporary quote rolled back');
    }
}
