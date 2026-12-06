<?php
// -----
// Part of the Edit Orders plugin by lat9 (lat9@vinosdefrutastropicales.com).
// Copyright (C) 2016-2026, Vinos de Frutas Tropicales
//
// Last updated: EO v5.0.6
//
namespace Zencart\Plugins\Admin\EditOrders;

use Zencart\Traits\NotifierManager;

if (!defined('IS_ADMIN_FLAG') || IS_ADMIN_FLAG !== true) {
    die('Illegal Access');
}

class EditOrders
{
    use NotifierManager;

    protected int $eo_action_level;
    protected string $logfile_name;
    protected int $orders_id;
    public bool $tax_updated;
    protected array $product_tax_descriptions;
    protected int $ot_sort_default;
    protected bool $productBeingAdded = false;

    protected bool $orderHasShipping;

    protected \order $order;
    protected \order_total $orderTotals;
    protected \shipping $shippingModules;

    public function __construct(int $orders_id = 0)
    {
        $this->eo_action_level = (int)zen_config('EO_DEBUG_ACTION_LEVEL');
        $this->logfile_name = DIR_FS_LOGS . '/eo_debug_' . $orders_id . date('_Ymd') . '.log';

        $this->orders_id = $orders_id;
        $this->tax_updated = false;
        $this->product_tax_descriptions = [];
    }

    public function getOrderTotalsObject(): \order_total
    {
        if (!isset($this->orderTotals)) {
            $this->orderTotals = new \order_total();
        }

        foreach ($this->orderTotals->modules as $module_file) {
            $class = pathinfo($module_file, PATHINFO_FILENAME);
            if (isset($GLOBALS[$class]->eoInfo)) {
                $GLOBALS[$class]->eoInfo['installed'] = isset($_SESSION['eo-totals'][$class]);
                if (isset($_SESSION['eo-totals'][$class])) {
                    $GLOBALS[$class]->eoInfo['value'] = $_SESSION['eo-totals'][$class]['value'];
                    $GLOBALS[$class]->eoInfo['title'] = $_SESSION['eo-totals'][$class]['title'];
                }
            }
        }

        return $this->orderTotals;
    }

    // -----
    // Called close to the start of the main edit_orders page processing. For
    // EO versions prior to 5.0.0, the majority of these checks were in
    // the eo_checks_and_warnings function.
    //
    public function checkEnvironment(): void
    {
        global $db, $messageStack;

        // -----
        // Ensure that some 'base' hidden configuration elements are present; they've been removed at times
        // by plugins' uninstall SQL scripts.
        //
        $reload = zen_config('PRODUCTS_OPTIONS_TYPE_SELECT') === null || zen_config('UPLOAD_PREFIX') === null || zen_config('TEXT_PREFIX') === null;
        if ($reload === true) {
            $db->Execute(
                "INSERT IGNORE INTO " . TABLE_CONFIGURATION . "
                    (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, date_added)
                 VALUES
                    ('Product option type Select', 'PRODUCTS_OPTIONS_TYPE_SELECT', '0', 'The number representing the Select type of product option.', 6, now()),
                    ('Upload prefix', 'UPLOAD_PREFIX', 'upload_', 'Prefix used to differentiate between upload options and other options', 6, now()),
                    ('Text prefix', 'TEXT_PREFIX', 'txt_', 'Prefix used to differentiate between text option values and other options', 6, now())"
            );
            zen_redirect(zen_href_link(FILENAME_EDIT_ORDERS, zen_get_all_get_params()));
        }

        // -----
        // Check to be sure that the admin's zen_add_tax function has been updated to remove
        // the unwanted pre-rounding that affects EO's calculations, denying
        // the usage of Edit Orders until the issue is resolved.
        //
        $value = zen_add_tax(5.1111, 0);
        if ($value != 5.1111) {
            $messageStack->add_session(ERROR_ZEN_ADD_TAX_ROUNDING, 'error');
            zen_redirect(zen_href_link(FILENAME_ORDERS, zen_get_all_get_params()));
        }

        // -----
        // The site's display of prices with/without tax must be the same on the
        // admin and storefront; otherwise, any update to the order's information
        // would be suspect.
        //
        if (zen_config('DISPLAY_PRICE_WITH_TAX_ADMIN') !== zen_config('DISPLAY_PRICE_WITH_TAX')) {
            $messageStack->add_session(ERROR_DISPLAY_PRICE_WITH_TAX, 'error');
            zen_redirect(zen_href_link(FILENAME_ORDERS, zen_get_all_get_params()));
        }

        // -----
        // Issue a notification, allowing other add-ons to add any warnings they might have.
        //
        $this->notify('EDIT_ORDERS_CHECKS_AND_WARNINGS');
    }

    public function setProductBeingAdded(bool $status): void
    {
        $this->productBeingAdded = $status;
    }
    public function productAddInProcess(): bool
    {
        return $this->productBeingAdded;
    }

    public function getOrder(): \order
    {
        $order = $this->order;
        unset($this->order);

        $this->getUnusedOrderTotalModules($order);

        return $order;
    }

    public function addProductToCart(string $uprid, array $product): array
    {
        global $db;

        $qty = $this->convertToIntOrFloat($product['qty']);
        $cart_product = $_SESSION['cart']->addProduct($uprid, $product['attributes'] ?? [], $qty);
        if (empty($cart_product)) {
            return [];
        }

        $this->notify('NOTIFY_EO_ADD_PRODUCT_TO_CART',
            [
                'uprid' => $uprid,
                'qty' => $qty,
                'product' => $product,
            ],
            $cart_product
        );

        return $cart_product;
    }

    // -----
    // 'Create' the order from EO's cart in the 'global' scope.
    //
    public function createOrderFromCart(): void
    {
        global $currencies, $order;

        if (!class_exists('currencies')) {
            require DIR_FS_CATALOG . DIR_WS_CLASSES . 'currencies.php';
        }
        $currencies ??= new \currencies();

        if (!class_exists('order')) {
            require DIR_FS_CATALOG . DIR_WS_CLASSES . 'order.php';
        }
        $order = new \order();
    }

    public function queryOrder(\order $order): bool
    {
        global $db;

        // -----
        // Register the order within a *temporary* copy in this class;
        // it'll be removed on edit_orders.php's subsequent call to
        // the getOrder method, above.
        //
        $this->order = $order;

        // -----
        // The base order-class' 'query' method doesn't (as of zc210) record whether/not the
        // order was created with wholesale pricing. If that field's not present in the
        // current order, query the database to add it.
        //
        if (!isset($order->info['is_wholesale'])) {
            $wholesale = $db->Execute(
                "SELECT is_wholesale
                   FROM " . TABLE_ORDERS . "
                  WHERE orders_id = " . $this->orders_id . "
                  LIMIT 1"
            );
            $order->info['is_wholesale'] = $wholesale->fields['is_wholesale'];
        }

        // -----
        // The base order-class' 'query' method processing sets the order's delivery address to
        // (bool)false if the shipping module is 'storepickup'. If that's the case,
        // restore the delivery-address information from the database.
        //
        if ($this->order->delivery === false) {
            $delivery_address = $db->Execute(
                "SELECT delivery_name AS `name`, delivery_company AS `company`, delivery_street_address AS street_address,
                        delivery_suburb AS suburb, delivery_city AS city, delivery_postcode AS postcode, delivery_state as `state`,
                        delivery_country AS country, delivery_address_format_id AS format_id
                   FROM " . TABLE_ORDERS . "
                  WHERE orders_id = " . $this->orders_id . "
                  LIMIT 1"
            );
            if ($delivery_address->EOF) {
                $this->order->delivery = [];
            } else {
                $this->order->delivery = $delivery_address->fields;
                $sql =
                    "SELECT countries_id AS `id`, countries_name AS `title`, countries_iso_code_2 AS iso_code_2, countries_iso_code_3 AS iso_code_3
                       FROM " . TABLE_COUNTRIES . "
                      WHERE countries_name = :country:
                        AND status = 1
                      LIMIT 1";
                $sql = $db->bindVars($sql, ':country:', $this->order->delivery['country'], 'string');
                $country_info = $db->Execute($sql);
                if (!$country_info->EOF) {
                    $this->order->delivery['country'] = $country_info->fields;
                } else {
                    $this->order->delivery['country'] = [
                        'id' => 0,
                        'title' => $order->delivery['country'],
                        'iso_code_2' => '',
                        'iso_code_3' => '',
                    ];
                }
            }
        }

        // -----
        // While the addresses in the storefront instance of an 'order' object, created by the
        // order-class' 'cart' method, contain 'state_code', 'zone_id' and 'country_id' elements,
        // the 'query' method doesn't.
        //
        $this->order->customer = $this->orderAddressFixup($this->order->customer);
        $this->order->delivery = $this->orderAddressFixup($this->order->delivery);
        $this->order->billing = $this->orderAddressFixup($this->order->billing);

        // -----
        // The storefront order's processing contains various pricing and flags in a float/int
        // format, while the order's query from the database has these as their string
        // representation.
        //
        // There are also some fields in a storefront order's 'info' array that aren't present
        // in an order's query.
        //
        // Note: If a product, product-option or product-option-value no longer exists (i.e.
        // it's been deleted from the store), the order can no longer be edited since no pricing or
        // product details are present. The called method has set the appropriate message to inform
        // the current admin of the condition.
        //
        if ($this->addOrConvertOrderFields() === false) {
            zen_redirect(zen_href_link(FILENAME_ORDERS, zen_get_all_get_params()));
        }

        // -----
        // Set the content type for this order.
        //
        $this->order->content_type = $this->setContentType($this->order->products);

        // -----
        // Ensure that the order's current country/zone are set into the session.
        //
        $this->getTaxLocations($order, ($order->content_type === 'virtual'));

        // -----
        // An order's query (as pulled from the database) doesn't match the storefront
        // signature when created from the cart.  Specifically, the order-object's tax_groups
        // aren't filled in for either the info or products elements.
        //
        $tax_groups_created = $this->createOrderTaxGroups();

        $order = clone $this->order;
        unset($order->statuses);
        $this->eoLog("\nqueryOrder, on exit\n" . json_encode($order, JSON_PRETTY_PRINT));

        return $tax_groups_created;
    }

    // -----
    // For a given order-address, add the elements to the order that are
    // present during checkout processing, but not when the order is queried.
    //
    protected function orderAddressFixup(array $address_info): array
    {
        if (empty($address_info)) {
            return [];
        }

        global $db;

        $country_id = (int)($address_info['country']['id'] ?? 0);
        $address_info['country_id'] = $country_id;

        $country_query = $db->Execute(
            "SELECT countries_id
               FROM " . TABLE_COUNTRIES . "
              WHERE countries_id = $country_id
                AND status = 1
              LIMIT 1"
        );
        if ($country_query->EOF) {
            $address_info['country_id'] = 0;
            return $address_info;
        }

        $state = zen_db_input($address_info['state']);
        $zone_query = $db->Execute(
            "SELECT * 
               FROM " . TABLE_ZONES . " 
              WHERE zone_country_id = $country_id 
                AND (zone_name = '$state' OR zone_code = '$state')
              LIMIT 1"
        );
        if ($zone_query->EOF) {
            $address_info['state_code'] = '';
            $address_info['zone_id'] = '0';
        } else {
            $address_info['state_code'] = $zone_query->fields['zone_code'];
            $address_info['zone_id'] = $zone_query->fields['zone_id'];
        }

        $address_info['format_id'] = (int)$address_info['format_id'];

        return $address_info;
    }

    // -----
    // Add fields that aren't present in a queried order and convert others
    // to align with their value-type during the checkout processing.
    //
    protected function addOrConvertOrderFields(): bool
    {
        global $messageStack;

        // -----
        // Add the 'info' array elements that aren't present in an order's query.
        //
        $this->order->info['subtotal'] = $this->getOrderTotalValue('ot_subtotal');

        // -----
        // Update various pricing elements within the order's info array
        // to match a storefront cart-created order's layout.
        //
        $this->order->info['total'] = (float)$this->order->info['total'];
        $this->order->info['tax'] = (float)$this->order->info['tax'];

        // -----
        // The order-class' query of an order doesn't include each product's unique
        // id (the products_prid) or its tax_class_id. Gather that information for use in rebuilding
        // each product's record.
        //
        global $db;
        $uprids_from_db = $db->Execute(
            "SELECT op.orders_products_id, op.products_prid, p.products_tax_class_id
               FROM " . TABLE_ORDERS_PRODUCTS . " op
                    LEFT JOIN " . TABLE_PRODUCTS . " p
                        ON p.products_id = op.products_id
              WHERE orders_id = " . $this->orders_id
        );
        $uprids = [];
        $tax_class_ids = [];
        foreach ($uprids_from_db as $next_record) {
            $uprids[$next_record['orders_products_id']] = $next_record['products_prid'];
            $tax_class_ids[$next_record['orders_products_id']] = $next_record['products_tax_class_id'];
        }

        // -----
        // Update various fields within the order's products' array to match the
        // format used in the storefront.
        //
        foreach ($this->order->products as &$next_product) {
            // -----
            // If the product's tax-class-id is null, that indicates that the
            // ordered product is no longer present in the database. The associated order
            // cannot be edited.
            //
            $products_id = (int)$next_product['id'];
            $next_product['tax_class_id'] = $tax_class_ids[$next_product['orders_products_id']];    //- Will be null if the product no longer exists!
            if ($next_product['tax_class_id'] === null) {
                $messageStack->add_session(sprintf(ERROR_PRODUCT_DOES_NOT_EXIST, $this->orders_id, zen_output_string_protected($next_product['name']), $products_id), 'error');
                return false;
            }

            $next_product['qty'] = $this->convertToIntOrFloat($next_product['qty']);
            $next_product['tax'] = (float)$next_product['tax'];
            $next_product['final_price'] = (float)$next_product['final_price'];
            $next_product['onetime_charges'] = $this->convertToIntOrFloat($next_product['onetime_charges']);
            $next_product['weight'] = $this->convertToIntOrFloat((string)$next_product['products_weight']);
            $next_product['products_weight'] = (float)$next_product['products_weight'];
            $next_product['products_virtual'] = (int)$next_product['products_virtual'];
            $next_product['product_is_always_free_shipping'] = (int)$next_product['product_is_always_free_shipping'];
            $next_product['products_quantity_order_min'] = (float)$next_product['products_quantity_order_min'];
            $next_product['products_quantity_order_units'] = (float)$next_product['products_quantity_order_units'];
            $next_product['products_quantity_order_max'] = (float)$next_product['products_quantity_order_max'];
            $next_product['products_quantity_mixed'] = (int)$next_product['products_quantity_mixed'];
            $next_product['products_mixed_discount_quantity'] = (int)$next_product['products_mixed_discount_quantity'];

            $uprid = $uprids[$next_product['orders_products_id']];
            $next_product['uprid'] = $uprid;

            $next_product['is_virtual'] = ($next_product['products_virtual'] === 1 || str_starts_with((string)$next_product['model'], 'GIFT'));

            if (!isset($next_product['attributes'])) {
                continue;
            }

            for ($i = 0, $n = count($next_product['attributes']); $i < $n; $i++) {
                $option_id = (int)$next_product['attributes'][$i]['option_id'];
                $value_id = (int)$next_product['attributes'][$i]['value_id'];
                $check = $db->Execute(
                    "SELECT products_attributes_id
                       FROM " . TABLE_PRODUCTS_ATTRIBUTES . "
                      WHERE products_id = $products_id
                        AND options_id = $option_id
                        AND options_values_id = $value_id
                      LIMIT 1"
                );
                if ($check->EOF) {
                    $messageStack->add_session(
                        sprintf(ERROR_PRODUCT_ATTRIBUTE_DOES_NOT_EXIST,
                            $this->orders_id,
                            zen_output_string_protected($next_product['attributes'][$i]['option']),
                            $option_id,
                            zen_output_string_protected($next_product['attributes'][$i]['value']),
                            $value_id,
                            zen_output_string_protected($next_product['name']),
                            $products_id
                        ),
                        'error'
                    );
                    return false;
                }
                $next_product['attributes'][$i]['option_id'] = $option_id;

                $download_check = $db->Execute(
                    "SELECT opa.orders_products_id
                       FROM " . TABLE_ORDERS_PRODUCTS_ATTRIBUTES . " opa
                            INNER JOIN " . TABLE_ORDERS_PRODUCTS_DOWNLOAD . " opd
                                ON opd.products_attributes_id = opa.orders_products_attributes_id
                      WHERE opa.products_prid = '$uprid'
                        AND opa.orders_id = " . (int)$this->orders_id . "
                        AND opa.products_options_values_id = $value_id
                        AND opa.products_options_id = $option_id
                      LIMIT 1"
                );

                if (!$download_check->EOF) {
                    $this->eoLog("\naddOrConvertOrderFields: Product $products_id, attribute is download, $option_id/$value_id");
                    $next_product['is_virtual'] = true;
                }
            }
        }

        // -----
        // Finally, the order's query doesn't pull in the sort_order of the order's various
        // order-total modules, requery the totals to ensure that that field is present.
        //
        $totals = $db->Execute(
            "SELECT title, text, class, value, sort_order
               FROM " . TABLE_ORDERS_TOTAL . "
              WHERE orders_id = " . (int)$this->orders_id . "
              ORDER BY sort_order"
        );
        foreach ($totals as $next_total) {
            $next_total_match = $next_total['title'] . $next_total['text'] . $next_total['class'] . $next_total['value'];
            foreach ($this->order->totals as $index => $ot) {
                if ($next_total_match === $ot['title'] . $ot['text'] . $ot['class'] . $ot['value']) {
                    $this->order->totals[$index]['sort_order'] = $next_total['sort_order'];
                    break;
                }
            }
        }

        return true;
    }

    // -----
    // Retrieve an order-total's value for the order.
    //
    protected function getOrderTotalValue(string $class): int|float|null
    {
        foreach ($this->order->totals as $next_total) {
            if ($next_total['class'] === $class) {
                return $this->convertToIntOrFloat($next_total['value']);
            }
        }
        return null;
    }

    // -----
    // Convert a string value to either an int or float, depending on
    // the presence of a '.' in the value.
    //
    public function convertToIntOrFloat(string $value): int|float
    {
        if (strpos($value, '.') === false) {
            return (int)$value;
        }
        return (float)$value;
    }

    // -----
    // Return the order's 'content_type', checking whether each product is virtual, is
    // a gift-certificate or includes a downloadable product.
    //
    // Note: The above determination has been previously handled by the EditOrders class.
    //
    public function setContentType(array $products): string
    {
        $virtual_products = 0;
        foreach ($products as $current_product) {
            if ($current_product['is_virtual'] === true) {
                $virtual_products++;
            }
        }

        $product_count = count($products);
        $this->eoLog("\nEditOrders::setContentType: Order contains $product_count unique products, $virtual_products of those are virtual");

        if ($virtual_products === 0) {
            $content_type = 'physical';
        } elseif ($virtual_products === $product_count) {
            $content_type = 'virtual';
        } else {
            $content_type = 'mixed';
        }
        return $content_type;
    }

    // -----
    // Attempt to recreate the order's tax-groups, based on the information
    // stored in the order's 'ot_tax' records.
    //
    protected function createOrderTaxGroups(): bool
    {
        // -----
        // First, traverse the recorded 'ot_tax' entries for the order,
        // attempting to reconstruct the storefront 'tax_groups' array.
        //
        if ($this->addTaxGroups() === false) {
            return false;
        }

        // -----
        // Next, determine which (if any) of the tax_group entries is associated
        // with the order's shipping.
        //
        if ($this->addShippingTaxGroup() === false) {
            return false;
        }

        // -----
        // Finally, traverse the products in the order, adding each product's cost to
        // its associated tax-groups.
        //
        foreach ($this->order->products as &$product) {
            $tax_description = $this->findTaxGroupNameFromValue($product['tax']);
            if ($tax_description === '') {
                global $messageStack;
                $messageStack->add_session(
                    sprintf(ERROR_NO_PRODUCT_TAX_DESCRIPTION,
                        $this->orders_id,
                        zen_output_string_protected($product['name']),
                        (string)$product['tax']
                    ),
                    'error'
                );
                return false;
            }

            $product['tax_description'] = $tax_description;
            $this->addCostToTaxGroup($tax_description, ($product['final_price'] * $product['qty']) + $product['onetime_charges']);
        }
        return true;
    }

    // -----
    // Add the tax_groups and tax_subtotals arrays to the order. If the tax groups
    // for the order can't be reliably reconstructed, (bool)false is returned.
    //
    // Notes:
    //
    // 1. If an order includes multiple tax-rates, the order's ot_tax can be recorded
    //    as a single entry (each description separated by ' + ') or as multiple entries,
    //    depending on the setting for 'Configuration :: My Store :: Show Split Tax Lines'.
    // 2. An order might not have any tax recorded, depending on the order's taxation and the
    //    setting for 'Configuration :: My Store :: Sales Tax Display Status'.
    // 3. Each tax-group's description **must** either include a textual indication of its
    //    tax-rate, e.g. FL Sales Tax (7%) or still be registered in the
    //    `tax_rates`/`tax_rates_description` database tables.
    //
    protected function addTaxGroups(): bool
    {
        $this->order->info['tax_groups'] = [];
        $this->order->info['tax_subtotals'] = [];

        $ot_tax_count = 0;
        foreach ($this->order->totals as $next_total) {
            if ($next_total['class'] !== 'ot_tax') {
                continue;
            }

            $ot_tax_count++;

            $tax_location_names = explode(' + ', $next_total['title']);
            foreach ($tax_location_names as $next_name) {
                $next_name = trim(rtrim($next_name, ':'));
                $this->order->info['tax_groups'][$next_name] = 0.0;
                if (preg_match('/(\d+\.?\d*%)/', $next_name, $matches) === 1) {
                    $tax_rate = $this->convertToIntOrFloat(rtrim($matches[1], '%'));
                } elseif ($next_total['value'] == 0) {
                    $tax_rate = 0;
                } else {
                    // -----
                    // Zen Cart normally records an order's tax-group title using the
                    // tax-rate's description, but that description is not required to
                    // contain the numeric percentage.  Resolve descriptions such as
                    // "North Carolina Food Tax" from the configured tax-rate record.
                    //
                    // Without this lookup, a valid order containing a single tax-group
                    // whose description omits the percentage cannot be edited.
                    //
                    $tax_rate = $this->findConfiguredTaxRateFromDescription($next_name);
                }
                $this->order->info['tax_subtotals'][$next_name] = [
                    'tax_rate' => $tax_rate ?? false,
                    'subtotal' => 0.0,
                ];
            }
        }

        // -----
        // If no ot_tax records were found and the order's tax is 0 (using a
        // loose comparison!), then the order falls under Note 2 above. Set
        // a default 0-value tax rate tax-group for follow-on processing.
        //
        if ($ot_tax_count === 0 && $this->order->info['tax'] == 0) {
            $this->order->info['tax_groups'][TEXT_UNKNOWN_TAX_RATE] = 0.0;
            $this->order->info['tax_subtotals'][TEXT_UNKNOWN_TAX_RATE] = [
                'tax_rate' => 0,
                'subtotal' => 0.0,
            ];
        }

        // -----
        // If exactly one description remains unresolved, use the one recorded
        // positive order tax-rate that has not already been assigned.  This
        // also supports historical orders if a configured description or rate
        // has changed since the order was placed.
        //
        $unresolved_groups = [];
        $assigned_rates = [];
        foreach ($this->order->info['tax_subtotals'] as $group_name => $tax_info) {
            if ($tax_info['tax_rate'] === false) {
                $unresolved_groups[] = $group_name;
            } elseif ($tax_info['tax_rate'] > 0) {
                $assigned_rates[(string)$tax_info['tax_rate']] = true;
            }
        }
        if (count($unresolved_groups) === 1) {
            $remaining_rates = array_diff_key($this->getRecordedOrderTaxRates(), $assigned_rates);
            if (count($remaining_rates) === 1) {
                $this->order->info['tax_subtotals'][$unresolved_groups[0]]['tax_rate'] = reset($remaining_rates);
            }
        }

        // -----
        // If no tax was recorded for the order or if a single tax-type was recorded,
        // the taxes are processable and no further action needs to be done here.
        //
        if (count($this->order->info['tax_groups']) <= 1) {
            return true;
        }

        // -----
        // Create combinations of the now-exploded tax-groups, inspired by
        // https://www.oreilly.com/library/view/php-cookbook/1565926811/ch04s25.html
        //
        $combinations = [[]];
        foreach (array_keys($this->order->info['tax_subtotals']) as $next_tax_group) {
            foreach ($combinations as $combination) {
                array_push($combinations, array_merge([$next_tax_group], $combination));
            }
        }

        global $messageStack;
        foreach ($combinations as $tax_groups) {
            if (count($tax_groups) <= 1) {
                continue;
            }
            $tax_subtotal = [
                'tax_rate' => 0,
                'subtotal' => 0.0,
                'parent_groups' => [],
            ];
            foreach ($tax_groups as $next_tax_group) {
                if ($this->order->info['tax_subtotals'][$next_tax_group]['tax_rate'] === false) {
                    $messageStack->add_session(sprintf(ERROR_CANT_DETERMINE_TAX_RATES, $this->orders_id), 'error');
                    return false;
                }
                $tax_subtotal['tax_rate'] += $this->order->info['tax_subtotals'][$next_tax_group]['tax_rate'];
                $tax_subtotal['parent_groups'][$next_tax_group] = $this->order->info['tax_subtotals'][$next_tax_group];
            }
            $tax_groups_combined = implode(' + ', $tax_groups);
            $this->order->info['tax_subtotals'][$tax_groups_combined] = $tax_subtotal;
        }

        return true;
    }

    // -----
    // Return the configured tax-rate associated with an order-total tax
    // description.  The order's recorded product/shipping rates are used to
    // disambiguate duplicate descriptions.  A single configured rate is used
    // directly only when the order contains no recorded positive tax-rate.
    //
    protected function findConfiguredTaxRateFromDescription(string $description): int|float|false
    {
        if (array_key_exists($description, $this->product_tax_descriptions)) {
            return $this->product_tax_descriptions[$description];
        }

        global $db;

        $sql =
            "SELECT tr.tax_rate
               FROM " . TABLE_TAX_RATES . " tr
                    INNER JOIN " . TABLE_TAX_RATES_DESCRIPTION . " trd
                        ON trd.tax_rates_id = tr.tax_rates_id
                       AND trd.language_id = :languageId:
              WHERE trd.tax_description = :taxDescription:";
        $sql = $db->bindVars($sql, ':languageId:', (int)$_SESSION['languages_id'], 'integer');
        $sql = $db->bindVars($sql, ':taxDescription:', $description, 'string');
        $tax_rate_records = $db->Execute($sql);

        $configured_rates = [];
        foreach ($tax_rate_records as $next_record) {
            $tax_rate = $this->convertToIntOrFloat((string)$next_record['tax_rate']);
            $configured_rates[(string)$tax_rate] = $tax_rate;
        }

        $recorded_rates = $this->getRecordedOrderTaxRates();

        $matching_rates = array_intersect_key($configured_rates, $recorded_rates);
        if (count($matching_rates) === 1) {
            $tax_rate = reset($matching_rates);
        } elseif (count($configured_rates) === 1 && count($recorded_rates) === 0) {
            $tax_rate = reset($configured_rates);
        } else {
            $tax_rate = false;
        }

        $this->product_tax_descriptions[$description] = $tax_rate;
        return $tax_rate;
    }

    protected function getRecordedOrderTaxRates(): array
    {
        $recorded_rates = [];
        foreach ($this->order->products as $product) {
            $tax_rate = $this->convertToIntOrFloat((string)$product['tax']);
            if ($tax_rate > 0) {
                $recorded_rates[(string)$tax_rate] = $tax_rate;
            }
        }
        if (isset($this->order->info['shipping_tax_rate'])) {
            $shipping_tax_rate = $this->convertToIntOrFloat((string)$this->order->info['shipping_tax_rate']);
            if ($shipping_tax_rate > 0) {
                $recorded_rates[(string)$shipping_tax_rate] = $shipping_tax_rate;
            }
        }

        return $recorded_rates;
    }

    // -----
    // Attempts to reconstruct the order's shipping cost and tax-group.
    //
    // Side-effects:
    //
    // - Sets orderHasShipping, depending on whether/not an ot_shipping order-total is present.
    // - Sets the order's shipping_cost, shipping_tax and shipping_tax_description.
    //
    protected function addShippingTaxGroup(): bool
    {
        global $messageStack;

        // -----
        // Determine the shipping cost associated with the order. If the order has no shipping
        // component, just note that fact and indicate that, thus far, the order's OK.
        //
        $shipping_cost = $this->getOrderTotalValue('ot_shipping');
        $this->orderHasShipping = ($shipping_cost !== null);
        if ($shipping_cost === null) {
            $this->order->info['shipping_cost'] = 0;
            $this->order->info['shipping_tax_rate'] = 0;
            $this->order->info['shipping_tax'] = 0;
            return true;
        }
        $this->order->info['shipping_cost'] = $shipping_cost;

        [$this->order->info['shipping_tax'], $shipping_tax_rate] = $this->getOrderShippingTax($this->order);

        $shipping_tax_rate = $this->convertToIntOrFloat((string)$shipping_tax_rate);
        $shipping_tax_description = $this->findTaxGroupNameFromValue($shipping_tax_rate);
        if ($shipping_tax_description === '') {
            $messageStack->add_session(sprintf(ERROR_NO_SHIPPING_TAX_DESCRIPTION, $this->orders_id, $shipping_tax_rate), 'error');
            return false;
        }

        $this->order->info['shipping_tax_rate'] = $shipping_tax_rate;
        $this->order->info['shipping_tax_description'] = $shipping_tax_description;

        // -----
        // If the site displays prices inclusive of tax, the order's shipping-cost currently
        // includes that tax. Back the tax out of that cost for the shipping-tax recalculation.
        //
        if (zen_config('DISPLAY_PRICE_WITH_TAX') === 'true') {
            $shipping_cost = round((float)($shipping_cost / (1 + $shipping_tax_rate / 100)), 6);
        }
        $this->order->info['shipping_cost'] = $shipping_cost;
        $this->order->info['shipping_tax'] = zen_calculate_tax($shipping_cost, $shipping_tax_rate);
        $this->addCostToTaxGroup($shipping_tax_description, $shipping_cost);

        return true;
    }

    // -----
    // Determine the tax-rate and associated tax for the order's shipping, giving a watching
    // observer the opportunity to override the calculations.
    //
    // Returns a simple array containing the shipping-tax and shipping-tax-rate.
    //
    protected function getOrderShippingTax(\order|\stdClass $order): array
    {
        $shipping_tax = false;
        $shipping_tax_rate = false;
        $this->notify('NOTIFY_EO_GET_ORDER_SHIPPING_TAX', $order, $shipping_tax, $shipping_tax_rate);
        if ($shipping_tax !== false && $shipping_tax_rate !== false) {
            $this->eoLog("calculateOrderShippingTax, override returning $shipping_tax, rate = $shipping_tax_rate.");
            return [$shipping_tax, $shipping_tax_rate];
        }

        // -----
        // If the order's shipping tax-rate was previously recorded, that tax rate is used.
        //
        if (isset($order->info['shipping_tax_rate'])) {
            $shipping_tax_rate = $order->info['shipping_tax_rate'];
            $shipping_tax = zen_calculate_tax((float)$order->info['shipping_cost'], (float)$shipping_tax_rate);

            $this->eoLog("calculateOrderShippingTax, using existing tax-rate, returning $shipping_tax, rate = $shipping_tax_rate.");
            return [$shipping_tax, $shipping_tax_rate];
        }

        // -----
        // Otherwise, this order was created prior to the order class' recording of
        // the shipping-tax-rate in the database. It'll be initialized and recorded at
        // this time, with a hidden order-status comment indicating that change.
        //
        $this->shippingModules ??= new \shipping();

        $shipping_tax_rate = 0;
        $shipping_module = $order->info['shipping_module_code'];
        if (!empty($GLOBALS[$shipping_module]) && is_object($GLOBALS[$shipping_module]) && !empty($GLOBALS[$shipping_module]->tax_class)) {
            $tax_location = $this->getTaxLocations($order, ($order->content_type === 'virtual'));
            $shipping_tax_rate = zen_get_tax_rate($GLOBALS[$shipping_module]->tax_class, $tax_location['country_id'], $tax_location['zone_id']);
        }

        global $db;
        $order_id = (int)$order->info['order_id'];
        $db->Execute(
            "UPDATE " . TABLE_ORDERS . "
                SET shipping_tax_rate = $shipping_tax_rate
              WHERE orders_id = $order_id
              LIMIT 1"
        );

        $tax_rate_message = sprintf(TEXT_SHIPPING_TAX_RATE_INITIALIZED, (string)$shipping_tax_rate);
        zen_update_orders_history($order_id, $tax_rate_message);
        zen_redirect(zen_href_link(FILENAME_EDIT_ORDERS, zen_get_all_get_params(['action']) . 'action=edit'));
    }
    public function getTaxLocations(\order|\stdClass $order, bool $is_virtual_order): array
    {
        if (zen_config('STORE_PRODUCT_TAX_BASIS') === 'Store' || $order->info['shipping_module_code'] === 'storepickup') {
            $customer_country_id = zen_config('STORE_COUNTRY');
            $customer_zone_id = zen_config('STORE_ZONE');
        } elseif (zen_config('STORE_PRODUCT_TAX_BASIS') === 'Billing' || $is_virtual_order === true) {
            $customer_country_id = $order->billing['country']['id'];
            $customer_zone_id = $order->billing['zone_id'];
        } else {
            $customer_country_id = $order->delivery['country']['id'];
            $customer_zone_id = $order->delivery['zone_id'];
        }

        $_SESSION['customer_country_id'] = $customer_country_id;
        $_SESSION['customer_zone_id'] = $customer_zone_id;

        return [
            'zone_id' => $customer_zone_id,
            'country_id' => $customer_country_id,
        ];
    }
    protected function findTaxGroupNameFromValue(int|float $value): string
    {
        $num_tax_groups = count($this->order->info['tax_subtotals']);
        foreach ($this->order->info['tax_subtotals'] as $group_name => $tax_info) {
            if ($tax_info['tax_rate'] !== false && $tax_info['tax_rate'] == $value) {
                return $group_name;
            }
        }

        // -----
        // Special-case a tax rate of 0%, adding a record to the order's
        // tax-groups and tax-subtotals into which these 0-value taxed
        // products (or shipping) can be accumulated.
        //
        if ($value == 0) {
            $group_name = sprintf(TEXT_UNKNOWN_TAX_RATE_MANUAL, '0');
            $this->order->info['tax_groups'][$group_name] = 0;
            $this->order->info['tax_subtotals'][$group_name] = [
                'tax_rate' => 0,
                'subtotal' => 0,
            ];
            return $group_name;
        }

        return '';
    }
    protected function addCostToTaxGroup(string $tax_group_description, int|float $value): void
    {
        $this->order->info['tax_subtotals'][$tax_group_description]['subtotal'] += $value;
        $this->order->info['tax_groups'][$tax_group_description] ??= 0;
        $this->order->info['tax_groups'][$tax_group_description] += $value * $this->order->info['tax_subtotals'][$tax_group_description]['tax_rate'] / 100;

        if (!isset($this->order->info['tax_subtotals'][$tax_group_description]['parent_groups'])) {
            return;
        }

        foreach ($this->order->info['tax_subtotals'][$tax_group_description]['parent_groups'] as $group_name => $subtotals) {
            $parent_group_shipping_tax = zen_add_tax($value, $subtotals['tax_rate']);
            $this->order->info['tax_subtotals'][$tax_group_description]['parent_groups'][$group_name]['subtotal'] += $parent_group_shipping_tax;
        }
    }

    // -----
    // For EO versions prior to 5.0.0, provided by the eo_get_available_shipping_modules
    // function.
    //
    public function getAvailableShippingModules(\order|\stdClass $order): array
    {
        $order_shipping_module = $order->info['shipping_module_code'];
        if ($order_shipping_module === '') {
            $shipping_unknown = [];
        } else {
            $shipping_unknown = [
                [
                    'id' => $order_shipping_module,
                    'text' => sprintf(TEXT_VALUE_UNKNOWN, $order_shipping_module),
                ],
            ];
        }

        if (empty(zen_config('MODULE_SHIPPING_INSTALLED'))) {
            return $shipping_unknown;
        }

        $use_strip_tags = zen_config('EO_SHIPPING_DROPDOWN_STRIP_TAGS') === 'true';
        $module_selections = [];
        $this->shippingModules ??= new \shipping();
        foreach ($this->shippingModules->modules as $module) {
            $class = pathinfo($module, PATHINFO_FILENAME);
            if ($class === $order_shipping_module) {
                $shipping_unknown = [];
            }
            if (isset($GLOBALS[$class])) {
                $module_selections[] = [
                    'id' => $GLOBALS[$class]->code,
                    'text' => ($use_strip_tags === true) ? strip_tags($GLOBALS[$class]->title) : $GLOBALS[$class]->title,
                ];
            }
        }

        return array_merge($shipping_unknown, $module_selections);
    }

    // -----
    // Processing based on eo_get_available_order_totals_class_values for EO versions
    // prior to v5.0.0.
    //
    public function getUnusedOrderTotalModules(\order|\stdClass $order): array
    {
        // -----
        // Create an instance of the order_total class which, in turn, loads all
        // the active order-total modules.
        //
        $this->getOrderTotalsObject();

        // -----
        // Order-total modules that are already in the order aren't unused. Note that
        // the in-core auto-calculating totals are automatically included in this list!
        //
        $totals_to_skip = ['ot_group_pricing', 'ot_tax', 'ot_loworderfee', 'ot_purchaseorder', 'ot_gv', 'ot_voucher', 'ot_cod_fee'];
        unset($_SESSION['eo-totals']);
        foreach ($order->totals as $next_ot) {
            $class = $next_ot['class'] ?? $next_ot['code'];
            $totals_to_skip[] = $class;
            if (isset($GLOBALS[$class]->eoInfo)) {
                $GLOBALS[$class]->eoInfo['installed'] = true;
                $GLOBALS[$class]->eoInfo['value'] = $next_ot['value'];
                $GLOBALS[$class]->eoInfo['title'] = $next_ot['title'];

                $_SESSION['eo-totals'][$class] = ['title' => $next_ot['title'], 'value' => $next_ot['value'],];
            }
        }

        // -----
        // Now, cycle through each of the currently-installed order-total modules to see
        // if any qualify to being added to the order.
        //
        $module_list = explode(';', str_replace('.php', '', zen_config('MODULE_ORDER_TOTAL_INSTALLED')));
        $unused_totals = [];
        foreach ($module_list as $class) {
            if (in_array($class, $totals_to_skip)) {
                continue;
            }

            if (isset($GLOBALS[$class]->eoInfo) || $class === 'ot_coupon') {
                if (property_exists($GLOBALS[$class], 'eoInfo')) {
                    $GLOBALS[$class]->eoInfo['installed'] = false;
                }
                if ($class === 'ot_coupon' || $GLOBALS[$class]->enabled === true) {
                    $unused_totals[] = [
                        'id' => $class,
                        'text' => $GLOBALS[$class]->title,
                    ];
                }
            }
        }
        $this->eoLog(
            "getUnusedOrderTotalModules(" . ($_GET['act'] ?? 'n/a') . ':' . ($_GET['method'] ?? 'n/a') . "). Totals on entry:\n" . $this->eoFormatArray($order->totals) .
            "\nSession eo-totals:\n" . $this->eoFormatArray($_SESSION['eo-totals'] ?? []) .
            "\nSkipped totals:\n" . $this->eoFormatArray($totals_to_skip) .
            "\nUnused totals:\n" . $this->eoFormatArray($unused_totals)
        );
        return $unused_totals;
    }

    public function getCreditSelections(string $ot_class): array
    {
        global $order;

        $order = $_SESSION['eoChanges']->getUpdatedOrder();
        $order_totals = $this->getOrderTotalsObject();

        $credit_selections = [];
        if (isset($GLOBALS[$ot_class]) && method_exists($GLOBALS[$ot_class], 'credit_selection')) {
            $credit_selections = $GLOBALS[$ot_class]->credit_selection();
        }
        return (is_array($credit_selections)) ? $credit_selections : [];
    }

    public function eoGetShippingTaxRate($order)
    {
        $shipping_tax_rate = false;
        $this->notify('NOTIFY_EO_GET_ORDER_SHIPPING_TAX_RATE', $order, $shipping_tax_rate);
        if ($shipping_tax_rate !== false) {
            $this->eoLog("\nEditOrders::eoGetShippingTaxRate, override returning rate = $shipping_tax_rate.", 'tax');
            return (empty($shipping_tax_rate)) ? 0 : $shipping_tax_rate;
        }

        return $_SESSION['eoChanges']->getUpdatedOrder()->info['shipping_tax_rate'];
    }

    public function eoOrderIsVirtual(): bool
    {
        return ($this->order->content_type === 'virtual');
    }

    // -----
    // Format an array for output to the debug log.
    //
    public function eoFormatArray(array $a): string
    {
        return json_encode($a, JSON_PRETTY_PRINT);
    }

    // -----
    // Retrieve the available stock for a product or product-variant.
    //
    // Note: The $cart_attributes contain an attribute array in the shopping_cart class'
    // format!
    //
    public function getProductsAvailableStock(string $products_uprid, array $cart_attributes): int|float
    {
        $stock_handled = false;
        $stock_quantity = 0;
        $this->notify('NOTIFY_EO_GET_PRODUCTS_AVAILABLE_STOCK', ['uprid' => $products_uprid, 'attributes' => $cart_attributes], $stock_quantity, $stock_handled);
        if ($stock_handled === false) {
            global $db;

            $check = $db->ExecuteNoCache(
                "SELECT products_quantity
                   FROM " . TABLE_PRODUCTS . "
                  WHERE products_id = " . (int)zen_get_prid($products_uprid) . "
                  LIMIT 1"
            );
            $stock_quantity = ($check->EOF) ? '0' : $check->fields['products_quantity'];
        }
        return $this->convertToIntOrFloat((string)$stock_quantity);
    }

    // -----
    // This method creates a hidden record in the order's status history.
    //
    public function eoRecordStatusHistory($oID, $message): void
    {
        zen_update_orders_history($oID, $message);
    }

    public function loadModuleLanguageFile(string $module_name, string $module_type): bool
    {
        global $languageLoader;

        return $languageLoader->loadModuleLanguageFile($module_name, $module_type);
    }

    public function getOrderInfoUpdateSql(array $original_values, array $updated_values): array
    {
        $order_info_updates = [];
        $updated_fields = array_keys($updated_values['changes']);
        foreach ($updated_fields as $key) {
            switch ($key) {
                case 'orders_status':
                    $order_info_updates[] = ['fieldName' => $key, 'value' => $updated_values[$key], 'type' => 'integer',];
                    break;
                case 'total':
                    $order_info_updates[] = ['fieldName' => 'order_total', 'value' => $updated_values[$key], 'type' => 'float',];
                    break;
                case 'tax':
                    $order_info_updates[] = ['fieldName' => 'order_tax', 'value' => $updated_values[$key], 'type' => 'float',];
                    break;
                case 'shipping_tax_rate':
                case 'order_weight':
                    $order_info_updates[] = ['fieldName' => $key, 'value' => $updated_values[$key], 'type' => 'float',];
                    break;
                case 'subtotal':
                    break;
                default:
                    $updated_value = is_string($updated_values[$key]) ? substr($updated_values[$key], 0, zen_field_length(TABLE_ORDERS, $key)) : $updated_values[$key];
                    $order_info_updates[] = ['fieldName' => $key, 'value' => $updated_value, 'type' => 'stringIgnoreNull',];
                    break;
            }
        }

        return $order_info_updates;
    }

    public function getAddressUpdateSql(string $field_prefix, array $original_values, array $updated_values): array
    {
        $address_updates = [];
        $updated_fields = array_keys($updated_values['changes']);
        $country_change = false;
        $state_zone_change = false;
        foreach ($updated_fields as $key) {
            switch ($key) {
                case 'country_id':
                    $country_change = true;
                    $country_id = (int)$updated_values['country_id'];
                    break;

                case 'zone_id':
                    $state_zone_change = true;
                    $zone_id = (int)$updated_values['zone_id'];
                    break;

                case 'state':
                    $state_zone_change = true;
                    $state = $updated_values['state'];
                    break;

                case 'company':
                case 'name':
                case 'street_address':
                case 'suburb':
                case 'city':
                case 'postcode':
                case 'telephone':
                case 'email_address':
                    $address_updates[] = ['fieldName' => $field_prefix . $key, 'value' => $updated_values[$key], 'type' => 'stringIgnoreNull',];
                    break;

                default:
                    $key_change = null;
                    $key_type = null;
                    $this->notify(
                        'NOTIFY_EO_UPDATING_ADDR_FIELD',
                        [
                            'original' => $original_values,
                            'field_prefix' => $field_prefix,
                            'field_name' => $key,
                            'updated_value' => $updated_values[$key],
                        ],
                        $key_change,
                        $key_type
                    );
                    $address_updates[] = ['fieldName' => $key_change ?? $key, 'value' => $updated_values[$key], 'type' => $key_type ?? 'stringIgnoreNull',];
                    break;
            }
        }

        if ($country_change === true) {
            $address_updates[] = ['fieldName' => $field_prefix . 'country', 'value' => zen_get_country_name($country_id), 'type' => 'stringIgnoreNull',];
            $address_updates[] = ['fieldName' => $field_prefix . 'address_format_id', 'value' => zen_get_address_format_id($country_id), 'type' => 'integer',];
        }

        if ($state_zone_change === true) {
            $country_id ??= $original_values['country_id'];
            $zone_name = zen_get_zone_name($country_id, $zone_id, 'no-zone');
            if ($zone_name === 'no-zone') {
                $zone_name = $state ?? '';
            }
            $address_updates[] = ['fieldName' => $field_prefix . 'state', 'value' => $zone_name, 'type' => 'stringIgnoreNull',];
        }

        return $address_updates;
    }

    public function updateOrderTotalsInDb(int $oID, array $ot_changes): string
    {
        global $db;

        $ot_updates = '<li>' . TEXT_OT_CHANGES . '<ol type="a">';
        foreach ($ot_changes as $ot_index => $ot_info) {
            $change_type = $ot_info['status'];
            $ot_class = $ot_info['label'];
            if ($change_type === 'added') {
                $ot = [
                    ['fieldName' => 'orders_id', 'value' => $oID, 'type' => 'integer'],
                    ['fieldName' => 'title', 'value' => $ot_info['title'], 'type' => 'string'],
                    ['fieldName' => 'text', 'value' => $ot_info['text'], 'type' => 'string'],
                    ['fieldName' => 'value', 'value' => $ot_info['value'], 'type' => 'float'],
                    ['fieldName' => 'class', 'value' => $ot_class, 'type' => 'string'],
                    ['fieldName' => 'sort_order', 'value' => $ot_info['sort_order'], 'type' => 'integer'],
                ];
                $db->perform(TABLE_ORDERS_TOTAL, $ot);
                $ot_updates .= '<li>' . sprintf(TEXT_ORDER_TOTAL_ADDED, $ot_class, $ot_info['updated']) . '</li>';
                continue;
            }

            if ($change_type === 'removed') {
                if ($ot_class !== 'ot_tax') {
                    $db->Execute(
                        "DELETE FROM " . TABLE_ORDERS_TOTAL . "
                          WHERE orders_id = " . (int)$oID . "
                            AND `class` = '" . $ot_class . "'
                          LIMIT 1"
                    );
                } else {
                    $db->Execute(
                        "DELETE FROM " . TABLE_ORDERS_TOTAL . "
                          WHERE orders_id = " . (int)$oID . "
                            AND `class` = '" . $ot_class . "'
                            AND `title` = '" . zen_db_input($ot_info['title']) . "'
                          LIMIT 1"
                    );
                }
                $ot_updates .= '<li>' . sprintf(TEXT_ORDER_TOTAL_REMOVED, $ot_class, $ot_info['original']) . '</li>';
                continue;
            }

            $and_clause = ($ot_class === 'ot_tax') ? (" AND `title` = '" . zen_db_input($ot_info['title']) . "'") : '';
            $ot = [
                ['fieldName' => 'title', 'value' => $ot_info['title'], 'type' => 'string'],
                ['fieldName' => 'text', 'value' => $ot_info['text'], 'type' => 'string'],
                ['fieldName' => 'value', 'value' => $ot_info['value'], 'type' => 'float'],
            ];
            $db->perform(
                TABLE_ORDERS_TOTAL,
                $ot,
                'update',
                'orders_id = ' . (int)$oID . " AND `class` = '" . $ot_class . "'" . $and_clause . ' LIMIT 1'
            );
            $ot_updates .= '<li>' . sprintf(TEXT_VALUE_CHANGED, $ot_class, $ot_info['original'], $ot_info['updated']) . '</li>';
        }

        $ot_updates .= '</ol></li>';
        return $ot_updates;
    }

    public function updateOrderedProductsInDb(int $oID, array $products_changes): string
    {
        global $db;

        $products_updates = '<li>' . TEXT_PRODUCT_CHANGES . '<ol type="a">';
        foreach ($products_changes as $uprid => $changes) {
            $products_updates .= '<li>' . $changes['label'] . '</li>';

            switch ($changes['status']) {
                case 'removed':
                    $orders_products_id = $changes['original']['orders_products_id'];
                    $db->Execute(
                        "DELETE FROM " . TABLE_ORDERS_PRODUCTS . "
                          WHERE orders_products_id = $orders_products_id
                          LIMIT 1"
                    );
                    $db->Execute(
                        "DELETE FROM " . TABLE_ORDERS_PRODUCTS_ATTRIBUTES . "
                          WHERE orders_products_id = $orders_products_id"
                    );
                    $db->Execute(
                        "DELETE FROM " . TABLE_ORDERS_PRODUCTS_DOWNLOAD . "
                          WHERE orders_products_id = $orders_products_id"
                    );

                    $product_quantity_updated = false;
                    $this->notify('NOTIFY_EO_PRODUCT_REMOVED', ['orders_products_id' => $orders_products_id, 'original_product' => $changes['original']], $product_quantity_updated);
                    if (zen_config('STOCK_LIMITED') === 'true' && $product_quantity_updated === false) {
                        $original_qty = $changes['original']['qty'];
                        $products_id = (int)$changes['original']['id'];
                        $db->Execute(
                            "UPDATE " . TABLE_PRODUCTS . "
                                SET products_quantity = products_quantity + $original_qty
                              WHERE products_id = $products_id
                              LIMIT 1"
                        );
                    }
                    break;

                case 'added':
                    $updated_product = $changes['updated'];
                    $sql_data_array = [
                        'orders_id' => $oID,
                        'products_id' => (int)$updated_product['id'],
                        'products_model' => $updated_product['model'],
                        'products_name' => $updated_product['name'],
                        'products_price' => $updated_product['price'],
                        'final_price' => $updated_product['final_price'],
                        'onetime_charges' => $updated_product['onetime_charges'],
                        'products_tax' => $updated_product['tax'],
                        'products_quantity' => $updated_product['qty'],
                        'products_priced_by_attribute' => $updated_product['products_priced_by_attribute'],
                        'product_is_free' => $updated_product['product_is_free'],
                        'products_discount_type' => $updated_product['products_discount_type'],
                        'products_discount_type_from' => $updated_product['products_discount_type_from'],
                        'products_prid' => $updated_product['uprid'],
                        'products_weight' => (float)$updated_product['weight'],
                        'products_virtual' => (int)$updated_product['products_virtual'],
                        'product_is_always_free_shipping' => (int)$updated_product['product_is_always_free_shipping'],
                        'products_quantity_order_min' => (float)$updated_product['products_quantity_order_min'],
                        'products_quantity_order_units' => (float)$updated_product['products_quantity_order_units'],
                        'products_quantity_order_max' => (float)$updated_product['products_quantity_order_max'],
                        'products_quantity_mixed' => (int)$updated_product['products_quantity_mixed'],
                        'products_mixed_discount_quantity' => (int)$updated_product['products_mixed_discount_quantity'],
                    ];
                    zen_db_perform(TABLE_ORDERS_PRODUCTS, $sql_data_array);

                    $orders_products_id = $db->insert_ID();
                    $sql_data_array['orders_products_id'] = $orders_products_id;
                    $product_quantity_updated = false;
                    $this->notify('NOTIFY_EO_PRODUCT_ADDED', ['sql' => $sql_data_array, 'updated_product' => $updated_product], $product_quantity_updated);

                    $products_id = (int)$updated_product['id'];
                    if (zen_config('STOCK_LIMITED') === 'true' && $product_quantity_updated === false) {
                        $db->Execute(
                            "UPDATE " . TABLE_PRODUCTS . "
                                SET products_quantity = products_quantity - " . $updated_product['qty'] . "
                              WHERE products_id = $products_id
                              LIMIT 1"
                        );
                    }

                    if (!empty($updated_product['attributes'])) {
                        if (zen_config('DOWNLOAD_ENABLED') === 'false') {
                            $additional_selects = '';
                            $additional_join = '';
                        } else {
                            $additional_selects = ', pad.products_attributes_maxdays, pad.products_attributes_maxcount, pad.products_attributes_filename';
                            $additional_join = 'LEFT JOIN ' . TABLE_PRODUCTS_ATTRIBUTES_DOWNLOAD . ' pad ON pad.products_attributes_id = pa.products_attributes_id';
                        }

                        foreach ($updated_product['attributes'] as $attribute) {
                            $attributes_query =
                                "SELECT po.products_options_name, pov.products_options_values_name,
                                        pa.options_values_price, pa.price_prefix,
                                        pa.product_attribute_is_free, pa.products_attributes_weight, pa.products_attributes_weight_prefix,
                                        pa.attributes_discounted, pa.attributes_price_base_included, pa.attributes_price_onetime,
                                        pa.attributes_price_factor, pa.attributes_price_factor_offset,
                                        pa.attributes_price_factor_onetime, pa.attributes_price_factor_onetime_offset,
                                        pa.attributes_qty_prices, pa.attributes_qty_prices_onetime,
                                        pa.attributes_price_words, pa.attributes_price_words_free,
                                        pa.attributes_price_letters, pa.attributes_price_letters_free" . $additional_selects . "
                                   FROM " . TABLE_PRODUCTS_ATTRIBUTES . " pa
                                        INNER JOIN " . TABLE_PRODUCTS_OPTIONS . " po
                                            ON po.products_options_id = pa.options_id
                                           AND po.language_id = " . $_SESSION['languages_id'] . "
                                        INNER JOIN " . TABLE_PRODUCTS_OPTIONS_VALUES . " pov
                                            ON pov.products_options_values_id = pa.options_values_id
                                           AND pov.language_id = " . $_SESSION['languages_id'] . "
                                        $additional_join
                                  WHERE pa.products_id = $products_id
                                    AND pa.options_id = " . (int)$attribute['option_id'] . "
                                    AND pa.options_values_id = " . (int)$attribute['value_id'] . "
                                  LIMIT 1";
                            $attributes_result = $db->Execute($attributes_query);
                            $attributes_values = $attributes_result->fields;

                            // -----
                            // A couple of the 'products_attributes' fields' values might be `NULL` and zen_db_perform's processing
                            // doesn't accept those values when run under PHP versions 8.1 and later. Those
                            // `NULL` values are converted to an empty string ('').
                            //
                            $sql_data_array = [
                                'orders_id' => $oID,
                                'orders_products_id' => $orders_products_id,
                                'products_options' => $attributes_values['products_options_name'],
                                'products_options_values' => $attribute['value'],
                                'options_values_price' => $attributes_values['options_values_price'],
                                'price_prefix' => $attributes_values['price_prefix'],
                                'product_attribute_is_free' => $attributes_values['product_attribute_is_free'],
                                'products_attributes_weight' => $attributes_values['products_attributes_weight'],
                                'products_attributes_weight_prefix' => $attributes_values['products_attributes_weight_prefix'],
                                'attributes_discounted' => $attributes_values['attributes_discounted'],
                                'attributes_price_base_included' => $attributes_values['attributes_price_base_included'],
                                'attributes_price_onetime' => $attributes_values['attributes_price_onetime'],
                                'attributes_price_factor' => $attributes_values['attributes_price_factor'],
                                'attributes_price_factor_offset' => $attributes_values['attributes_price_factor_offset'],
                                'attributes_price_factor_onetime' => $attributes_values['attributes_price_factor_onetime'],
                                'attributes_price_factor_onetime_offset' => $attributes_values['attributes_price_factor_onetime_offset'],
                                'attributes_qty_prices' => $attributes_values['attributes_qty_prices'] ?? '',
                                'attributes_qty_prices_onetime' => $attributes_values['attributes_qty_prices_onetime'] ?? '',
                                'attributes_price_words' => $attributes_values['attributes_price_words'],
                                'attributes_price_words_free' => $attributes_values['attributes_price_words_free'],
                                'attributes_price_letters' => $attributes_values['attributes_price_letters'],
                                'attributes_price_letters_free' => $attributes_values['attributes_price_letters_free'],
                                'products_options_id' => (int)$attribute['option_id'],
                                'products_options_values_id' => (int)$attribute['value_id'],
                                'products_prid' => $updated_product['uprid'],
                            ];
                            zen_db_perform(TABLE_ORDERS_PRODUCTS_ATTRIBUTES, $sql_data_array);
                            $opa_insert_id = $db->insert_ID();

                            $sql_data_array['orders_products_attributes_id'] = $opa_insert_id;
                            $this->notify('NOTIFY_EO_PRODUCT_ATTRIBUTE_ADDED', ['sql' => $sql_data_array, 'attribute' => $attribute, 'attribute_db_values' => $attributes_values]);

                            if (zen_config('DOWNLOAD_ENABLED') === 'true' && !empty($attributes_values['products_attributes_filename'])) {
                                $sql_data_array = [
                                    'orders_id' => $oID,
                                    'orders_products_id' => $orders_products_id,
                                    'orders_products_filename' => $attributes_values['products_attributes_filename'],
                                    'download_maxdays' => $attributes_values['products_attributes_maxdays'],
                                    'download_count' => $attributes_values['products_attributes_maxcount'],
                                    'products_prid' => $updated_product['uprid'],
                                    'products_attributes_id' => $opa_insert_id,
                                ];
                                zen_db_perform(TABLE_ORDERS_PRODUCTS_DOWNLOAD, $sql_data_array);
                                $opd_insert_id = $db->insert_ID();

                                $this->notify('NOTIFY_EO_PRODUCT_DOWNLOAD_ADDED', ['opd_insert_id' => $opd_insert_id, 'sql' => $sql_data_array]);
                            }
                        }
                    }
                    break;

                default:
                    $updated_product = $changes['updated'];
                    $orders_products_id = $updated_product['orders_products_id'];
                    $orders_products_update = [
                        ['fieldName' => 'products_model', 'value' => $updated_product['model'], 'type' => 'string'],
                        ['fieldName' => 'products_name', 'value' => $updated_product['name'], 'type' => 'string'],
                        ['fieldName' => 'products_price', 'value' => $updated_product['price'], 'type' => 'float'],
                        ['fieldName' => 'final_price', 'value' => $updated_product['final_price'], 'type' => 'float'],
                        ['fieldName' => 'products_tax', 'value' => $updated_product['tax'], 'type' => 'float'],
                        ['fieldName' => 'products_quantity', 'value' => $updated_product['qty'], 'type' => 'float'],
                        ['fieldName' => 'onetime_charges', 'value' => $updated_product['onetime_charges'], 'type' => 'float'],
                    ];
                    $db->perform(TABLE_ORDERS_PRODUCTS, $orders_products_update, 'update', "orders_products_id = $orders_products_id LIMIT 1");

                    $product_quantity_updated = false;
                    $changed_qty = $changes['changed_qty'];
                    $this->notify('NOTIFY_EO_PRODUCT_CHANGED',
                        [
                            'orders_products_id' => $orders_products_id,
                            'original_product' => $changes['original'],
                            'updated_product' => $updated_product,
                            'changed_qty' => $changed_qty,
                        ],
                        $product_quantity_updated
                    );
                    if (zen_config('STOCK_LIMITED') === 'true' && $product_quantity_updated === false) {
                        $products_id = (int)$changes['updated']['id'];
                        if ($changed_qty >= 0) {
                            $db->Execute(
                                "UPDATE " . TABLE_PRODUCTS . "
                                    SET products_quantity = products_quantity - $changed_qty
                                  WHERE products_id = $products_id
                                  LIMIT 1"
                            );
                        } else {
                            $db->Execute(
                                "UPDATE " . TABLE_PRODUCTS . "
                                    SET products_quantity = products_quantity + " . ($changed_qty * -1) . "
                                  WHERE products_id = $products_id
                                  LIMIT 1"
                            );
                        }
                    }
                    break;
            }
        }

        $products_updates .= '</ol></li>';
        return $products_updates;
    }

    public function eoLog(string $message, string $message_type = 'general'): void
    {
        if ($this->eo_action_level !== 0) {
            $date = ($message_type === 'with-date') ? "\n" . date('Y-m-d H:i:s: ') : '';
            error_log($date . "$message\n", 3, $this->logfile_name);
        }
    }
}
