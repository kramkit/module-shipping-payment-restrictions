<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\CheckoutContext;
use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (
    ($argv[1] ?? '') !== '--isolated'
    || !in_array($argv[2] ?? '', ['frontend', 'adminhtml'], true)
    || !ctype_digit($argv[3] ?? '1') || (int)($argv[3] ?? 1) < 1
) {
    throw new InvalidArgumentException('On a test store supply --isolated frontend|adminhtml [store ID].');
}

require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$area = $argv[2];
$admin = $area === Area::AREA_ADMINHTML;
$om->get(State::class)->setAreaCode($area);
$om->configure($om->get(ConfigLoaderInterface::class)->load($area));
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$customers = $resource->getTableName('customer_entity');
$store = $om->get(StoreManagerInterface::class)->getStore((int)($argv[3] ?? 1));
$storeId = (int)$store->getId();
$website = (int)$store->getWebsiteId();
$config = $om->create(MutableScopeConfigInterface::class);
$policy = $om->create(Policy::class, ['config' => $config]);
$repository = $om->get(RuleRepository::class);
$validator = $om->get(RuleValidator::class);
$session = $admin ? null : $om->get(Session::class);
$context = $om->get(CheckoutContext::class);
$channel = $admin ? 'admin' : 'storefront';
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Failed check: ' . $label);
    }
    fwrite(STDOUT, 'OK ' . $label . PHP_EOL);
};
$check(!$session?->getCustomerId() && !$repository->all(true), 'clean session and rule set');
$check($context->channel() === $channel, 'native Magento area identifies the channel');
$email = 'scope-' . bin2hex(random_bytes(10)) . '@example.test';
$db->beginTransaction();
try {
    // An uncommitted, passwordless profile exercises the native customer repository without sending mail.
    $db->insert($customers, [
        'website_id' => $website, 'store_id' => $storeId, 'email' => $email, 'group_id' => 1,
        'firstname' => 'Sam', 'lastname' => 'Example', 'dob' => '1980-04-16', 'created_at' => '2020-05-01 12:00:00',
    ]);
    $id = (int)$db->lastInsertId($customers);
    $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)
        ->setCustomerEmail($email)->setCustomerIsGuest(false)->setCustomerId($id)->setCustomerGroupId(1);
    $address = $quote->getShippingAddress()->setCountryId('US')->setPostcode('94105');
    $quote->getBillingAddress()->setCountryId('CA')->setCompany('Atelier Montréal');
    $fields = array_fill_keys([
        'customer_id', 'customer_website', 'registered', 'account_days', 'age', 'logged_in',
        'company', 'email_domain', 'billing_country', 'order_count',
    ], true);
    $windows = ['30:' => ['days' => 30, 'statuses' => []]];
    $facts = static fn() => $context->build($quote, $address, $fields, $windows, null);
    if (!$admin) {
        $anonymous = $facts();
        $check(
            $anonymous['logged_in'] === 'no' && !isset($anonymous['customer_id']) && !isset($anonymous['age']),
            'an unverified quote does not disclose its customer profile'
        );
        $session->setCustomerId($id);
    }
    $profile = $facts();
    $check(
        $profile['logged_in'] === 'yes' && (int)$profile['customer_id'] === $id
        && (int)$profile['customer_website'] === $website && $profile['registered'] === '2020-05-01'
        && $profile['account_days'] > 0 && $profile['age'] > 21,
        'the assigned profile is available in the correct channel'
    );
    $check(
        $profile['billing_country'] === 'CA' && $profile['company'] === 'Atelier Montréal'
        && $profile['email_domain'] === 'example.test' && $profile['history']['30:']['order_count'] === 0,
        'billing facts and an empty customer order window are preserved'
    );
    $base = [
        'name' => $email, 'status' => 'active', 'type' => 'payment', 'action' => 'block',
        'stores' => [$storeId], 'websites' => [$website], 'channel' => $channel,
    ];
    $conditions = [
        ['field' => 'logged_in', 'operator' => 'in', 'value' => 'yes'],
        ['field' => 'customer_id', 'operator' => 'eq', 'value' => (string)$id],
        ['field' => 'billing_country', 'operator' => 'in', 'value' => 'CA'],
        ['field' => 'order_count', 'operator' => 'eq', 'value' => '0', 'days' => 30],
    ];
    $rules = [
        [
            'methods' => 'checkmo', 'skip_coupons' => 'SAVE-*', 'skip_on' => '0081',
            'groups' => [['match' => 'all', 'conditions' => $conditions]],
        ],
        ['methods' => 'wrong_channel', 'channel' => $admin ? 'storefront' : 'admin'],
        ['methods' => 'wrong_store', 'stores' => [$storeId === 1 ? 2 : 1]],
        ['methods' => 'wrong_website', 'websites' => [$website === 1 ? 2 : 1], 'display' => 'notice'],
        [
            'methods' => 'promotion', 'activate_on' => '0091',
            'groups' => [['match' => 'all', 'conditions' => [
                ['field' => 'country', 'operator' => 'in', 'value' => 'FR'],
            ]]],
        ],
    ];
    foreach ($rules as $rule) {
        $repository->save($validator->validate($rule + $base), 0, 0, 0);
    }
    $choices = array_column($rules, 'methods');
    $blocked = static fn() => array_keys($policy->blocked($quote, 'payment', $choices));
    $check($blocked() === ['checkmo'], 'channel, website, store, account and billing scopes');
    $check(!$policy->hasNotices($quote), 'a different website cannot enable the notice widget');
    $quote->setCouponCode('SAVE-25');
    $check(!$blocked(), 'a matching coupon exempts the cart');
    $quote->setCouponCode(null);
    $address->setAppliedRuleIds('81,91');
    $check($blocked() === ['promotion'], 'address promotions activate and exempt independently');
    $address->setAppliedRuleIds(null);
    $config->setValue('kramkit_restrictions/general/enabled', 0, ScopeInterface::SCOPE_STORE, $storeId);
    $check(!$blocked(), 'pausing enforcement immediately restores native choices');
    $config->setValue('kramkit_restrictions/general/enabled', 1, ScopeInterface::SCOPE_STORE, $storeId);
    $check($blocked() === ['checkmo'], 're-enabling enforcement immediately restores restrictions');
    $quote->setCustomerIsGuest(true);
    $check(!$blocked(), 'a guest quote cannot match the assigned profile');
} finally {
    $session?->setCustomerId(null);
    $db->rollBack();
    $check(
        !$db->fetchOne($db->select()->from($customers, 'entity_id')->where('email = ?', $email))
        && !$repository->all(true),
        'profile and rules rolled back'
    );
}
