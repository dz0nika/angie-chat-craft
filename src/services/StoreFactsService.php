<?php

namespace Dz0nika\AngieChatCraft\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\conditions\orders\ItemSubtotalConditionRule;
use craft\commerce\elements\conditions\orders\ItemTotalConditionRule;
use craft\commerce\elements\conditions\orders\ShippingAddressZoneConditionRule;
use craft\commerce\elements\conditions\orders\TotalPriceConditionRule;
use craft\commerce\models\Sale;
use craft\commerce\models\ShippingRule;
use craft\commerce\models\Store;
use craft\commerce\Plugin as Commerce;
use craft\elements\conditions\addresses\CountryConditionRule;

/**
 * What the store's checkout knows and no page says: the countries it accepts
 * and its shipping methods. Only prices that are the same for every order are
 * sent; anything that depends on weight, items or a carrier has none, so the
 * assistant never promises a price the checkout won't show.
 */
class StoreFactsService extends Component
{
    /**
     * @return array{countries: list<string>, currency: ?string, shipping: list<array{method: string, price: ?float, min_total: ?float, countries: list<string>, zones: list<string>}>, promotions: list<array{name: string, percent: ?float, from: ?string, to: ?string, all_products: bool}>}|null
     */
    public function facts(): ?array
    {
        if (! class_exists(Commerce::class) || ! Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            return null;
        }

        try {
            $commerce = Commerce::getInstance();
            // ponytail: the primary site's store; per-site facts when a client runs several Commerce stores.
            $store = $commerce->getStores()->getStoreBySiteId(Craft::$app->getSites()->getPrimarySite()->id);
            if (! $store) {
                return null;
            }

            return [
                'countries' => array_values($store->getSettings()->getCountries()),
                'currency' => $store->getCurrency()?->getCode(),
                'shipping' => $this->shipping($store),
                'promotions' => $this->promotions($store),
            ];
        } catch (\Throwable $e) {
            Craft::warning('Angie Chat: store facts failed: ' . $e->getMessage(), __METHOD__);

            return null;
        }
    }

    /**
     * Sales for every shopper that run now or ended in the last two weeks,
     * with their dates. Planned ones are never sent: the store announces those.
     */
    private function promotions(Store $store): array
    {
        $commerce = Commerce::getInstance();
        $now = new \DateTime();
        $oldest = (clone $now)->modify('-14 days');
        $rows = [];

        try {
            $rules = array_merge(
                // Commerce 5: price rules; a rule that isn't a sale price is just the price.
                $commerce->getCatalogPricingRules()->getAllCatalogPricingRules($store->id)->filter(fn ($rule) => $rule->isPromotionalPrice)->all(),
                // Stores upgraded from Commerce 4 may still use sales.
                $commerce->getSales()->getAllSales(),
            );
        } catch (\Throwable $e) {
            Craft::warning('Angie Chat: promotions failed: ' . $e->getMessage(), __METHOD__);

            return [];
        }

        foreach ($rules as $rule) {
            try {
                $isSale = $rule instanceof Sale;
                $forEveryone = $isSale ? $rule->allGroups : $this->conditionRules($rule, 'getCustomerCondition') === [];
                if (! $rule->enabled || ! $forEveryone || ($rule->dateFrom && $rule->dateFrom > $now) || ($rule->dateTo && $rule->dateTo < $oldest)) {
                    continue;
                }
                $rows[] = [
                    'name' => mb_substr((string) $rule->name, 0, 100),
                    'percent' => $rule->apply === 'byPercent' && $rule->applyAmount ? round(abs($rule->applyAmount) * 100, 2) : null,
                    'from' => $rule->dateFrom?->format('c'),
                    'to' => $rule->dateTo?->format('c'),
                    'all_products' => $isSale
                        ? $rule->allPurchasables && $rule->allCategories
                        : $this->conditionRules($rule, 'getProductCondition') === [] && $this->conditionRules($rule, 'getVariantCondition') === [] && $this->conditionRules($rule, 'getPurchasableCondition') === [],
                ];
            } catch (\Throwable) {
                continue;
            }
        }

        return array_slice($rows, 0, 20);
    }

    private function shipping(Store $store): array
    {
        $commerce = Commerce::getInstance();
        $zones = $commerce->getShippingZones()->getAllShippingZones($store->id)->keyBy('id');
        $rows = [];

        foreach ($commerce->getShippingMethods()->getAllShippingMethods($store->id) as $method) {
            if (! $method->getIsEnabled()) {
                continue;
            }
            // A condition on the method itself: who gets it can't be told here.
            $conditional = $this->conditionRules($method, 'getOrderCondition') !== []
                || $this->conditionRules($method, 'getCustomerCondition') !== [];

            foreach ($method->getShippingRules() as $rule) {
                if (! $rule instanceof ShippingRule || ! $rule->enabled) {
                    continue;
                }
                [$fixed, $minTotal, $zoneIds] = $this->readRule($rule);
                $ruleZones = $zones->whereIn('id', $zoneIds);
                $rows[] = [
                    'method' => mb_substr((string) $method->getName(), 0, 100),
                    'price' => $fixed && ! $conditional ? round($rule->baseRate, 2) : null,
                    'min_total' => $fixed && ! $conditional ? $minTotal : null,
                    'zones' => $ruleZones->map(fn ($zone) => mb_substr((string) $zone->name, 0, 60))->values()->all(),
                    'countries' => $ruleZones->map(fn ($zone) => $this->countries($zone))->flatten()->unique()->values()->all(),
                ];
            }
        }

        return array_slice($rows, 0, 30);
    }

    /**
     * Whether every order the rule matches pays the same, the order total it
     * starts at, and its zones. An unknown condition makes it not fixed.
     *
     * @return array{bool, ?float, list<int>}
     */
    private function readRule(ShippingRule $rule): array
    {
        $fixed = ! $rule->perItemRate && ! $rule->percentageRate && ! $rule->weightRate
            && trim((string) $rule->orderConditionFormula) === ''
            && $this->conditionRules($rule, 'getCustomerCondition') === [];
        foreach ($rule->getShippingRuleCategories() as $category) {
            $fixed = $fixed && ! $category->perItemRate && ! $category->percentageRate && ! $category->weightRate;
        }

        $minTotal = null;
        $zoneIds = [];
        foreach ($this->conditionRules($rule, 'getOrderCondition') as $condition) {
            if ($condition instanceof ShippingAddressZoneConditionRule && $condition->operator === 'in') {
                $zoneIds = array_map('intval', $condition->getValues());
            } elseif (($condition instanceof ItemSubtotalConditionRule || $condition instanceof ItemTotalConditionRule || $condition instanceof TotalPriceConditionRule)
                && in_array($condition->operator, ['>', '>='], true) && is_numeric($condition->value)) {
                $minTotal = (float) $condition->value;
            } else {
                $fixed = false;
            }
        }

        return [$fixed, $minTotal, $zoneIds];
    }

    /** Condition rules, or none: some conditions only exist in later Commerce 5 versions. */
    private function conditionRules(object $model, string $getter): array
    {
        return method_exists($model, $getter) ? array_values($model->$getter()->getConditionRules()) : [];
    }

    /** @return list<string> */
    private function countries($zone): array
    {
        $codes = [];
        foreach ($zone->getCondition()->getConditionRules() as $condition) {
            if ($condition instanceof CountryConditionRule && $condition->operator === 'in') {
                $codes = array_merge($codes, $condition->getValues());
            }
        }

        return $codes;
    }
}
