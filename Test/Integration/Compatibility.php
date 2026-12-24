<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\MethodIndex;
use KramKit\ShippingPaymentRestrictions\Model\RequestStateInterface;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

require 'app/bootstrap.php';

$registrar = new ComponentRegistrar();
$module = $registrar->getPath(ComponentRegistrar::MODULE, 'KramKit_ShippingPaymentRestrictions');
if (!$module || realpath($module) !== realpath(dirname(__DIR__, 2))) {
    throw new RuntimeException('Run the installed module from its Magento root.');
}

$checks = 0;
foreach (['Policy', 'CatalogAttributes', 'CustomerFacts', 'QuoteFacts', 'StockFacts', 'SourceForecast'] as $name) {
    $class = 'KramKit\\ShippingPaymentRestrictions\\Model\\' . $name;
    if (
        !is_subclass_of($class, RequestStateInterface::class) || !method_exists($class, '_resetState')
        || (interface_exists(ResetAfterRequestInterface::class)
            && !is_subclass_of($class, ResetAfterRequestInterface::class))
    ) {
        throw new RuntimeException("Missing request reset behavior in $name.");
    }
    ++$checks;
}
$optional = [];
foreach (['/etc/di.xml', '/etc/frontend/di.xml', '/etc/graphql/di.xml'] as $path) {
    $file = $module . $path;
    foreach (simplexml_load_file($file)->type as $type) {
        $class = (string)$type['name'];
        foreach ($type->plugin as $plugin) {
            $implementation = new ReflectionClass((string)$plugin['type']);
            if (!class_exists($class) && !interface_exists($class)) {
                if (!preg_match('/^(Hyva|KramKit|PayPal|Magento\\\\(Paypal|PaymentServices|QuoteGraphQl))/', $class)) {
                    throw new RuntimeException("Missing dependency $class.");
                }
                $optional[$class] = true;
                continue;
            }
            $target = new ReflectionClass($class);
            $found = false;
            foreach ($implementation->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (!preg_match('/^(before|around|after)([A-Z].*)$/', $method->name, $match)) {
                    continue;
                }
                $name = lcfirst($match[2]);
                if (!$target->hasMethod($name)) {
                    continue;
                }
                $contract = $target->getMethod($name);
                $offset = $match[1] === 'before' ? 1 : 2;
                if (
                    !$contract->isPublic() || $contract->isFinal() || $contract->isStatic() || $target->isFinal()
                    || $method->getNumberOfRequiredParameters() > $contract->getNumberOfParameters() + $offset
                ) {
                    throw new RuntimeException("Incompatible interception of $class::$name.");
                }
                $found = true;
                ++$checks;
            }
            if (!$found) {
                throw new RuntimeException("No interception point for $class in " . $implementation->getName());
            }
        }
    }
}

$rule = (new RuleValidator())->validate([
    'name' => 'Company terms', 'status' => 'active', 'type' => 'payment', 'methods' => 'invoice_*',
    'action' => 'block', 'groups' => [['match' => 'all', 'conditions' => [
        ['field' => 'company_role_id', 'operator' => 'in', 'value' => '7,15'],
        ['field' => 'company_status', 'operator' => 'in', 'value' => 'pending,blocked'],
    ]]],
]) + ['id' => 1];
$codes = ['invoice_monthly', 'banktransfer'];
$facts = ['store_id' => 1, 'now' => '2026-01-01 12:00', 'company_role_id' => [5, 7], 'company_status' => 'pending'];
$index = new MethodIndex([$rule]);
if (array_keys((new Engine())->blockedMethods($index->forCodes($codes), $facts, $codes)) !== [$codes[0]]) {
    throw new RuntimeException('Incorrect payment decision.');
}
printf(
    "OK PHP %s, %d contract checks, %d optional targets absent, policy verified.\n",
    PHP_VERSION,
    $checks,
    count($optional)
);
