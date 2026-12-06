<?php
/**
 * Plugin Name: 36 Cycling – bol.com-koppeling (prijs en voorraad)
 * Description: Vervangt het bol-kanaal van Channable. Stuurt elke 15 minuten (en kort na een voorraadwijziging) de prijs en
 *              voorraad per EAN naar bol.com via de Retailer API v10, met dezelfde regels als in Channable:
 *              - alleen gepubliceerde NL-producten met prijs, geldige EAN en foto; geen trainingspakken;
 *              - voorraad <= 2 → 0 op bol (Channable verwijderde de aanbieding; wij laten hem staan met voorraad 0);
 *              - prijs = normale prijs (zoals de feed), onder € 20 → + € 6;
 *              - nieuwe aanbieding: staat Nieuw, zelf verzenden (FBR), levertijd 2-3d, referentie = feed-id.
 *              Aanbiedingen op bol zonder passend product in de webshop gaan naar voorraad 0 (niet verwijderd).
 *              Sleutel in wp-config.php: C36_BOL_CLIENT_ID en C36_BOL_CLIENT_SECRET.
 *              Modus (optie c36_bol_mode): 'dry' = alleen berekenen en loggen (standaard), 'live' = echt versturen, 'off'.
 *              Beheer via REST (manage_woocommerce): GET c36/v1/bol/status, POST c36/v1/bol/run, POST c36/v1/bol/mode.
 *              Zie Obsidian 36/Website/Channable (vervangen).md.
 * Author: 36cycling
 */

if (!defined('ABSPATH')) {
    exit;
}

const C36_BOL_API = 'https://api.bol.com';
const C36_BOL_V10 = 'application/vnd.retailer.v10+json';
const C36_BOL_HOOK = 'c36_bol_sync';
const C36_BOL_MIN_STOCK = 3;          // minder dan dit → 0 op bol
const C36_BOL_CHEAP_LIMIT = 20.0;     // onder dit bedrag...
const C36_BOL_CHEAP_EXTRA = 6.0;      // ...komt dit erbij
const C36_BOL_DELIVERY = '2-3d';
const C36_BOL_EXPORT_MAX_AGE = 21600; // 6 uur: daarna het bol-aanbod opnieuw inlezen

function c36_bol_configured()
{
    return defined('C36_BOL_CLIENT_ID') && defined('C36_BOL_CLIENT_SECRET') && C36_BOL_CLIENT_ID && C36_BOL_CLIENT_SECRET;
}

function c36_bol_mode()
{
    $m = get_option('c36_bol_mode', 'dry');
    return in_array($m, ['off', 'dry', 'live'], true) ? $m : 'dry';
}

/* ---------- Planning ---------- */

add_filter('cron_schedules', function ($s) {
    $s['c36_15min'] = ['interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Elke 15 minuten (bol)'];
    return $s;
});

add_action('init', function () {
    if (c36_bol_configured() && c36_bol_mode() !== 'off' && !wp_next_scheduled(C36_BOL_HOOK)) {
        wp_schedule_event(time() + 60, 'c36_15min', C36_BOL_HOOK);
    }
});

add_action(C36_BOL_HOOK, function () {
    c36_bol_run();
});

// Kort na een voorraadwijziging (bijv. een bestelling in de webshop) een extra ronde, zodat bol snel bijgewerkt is.
foreach (['woocommerce_product_set_stock', 'woocommerce_variation_set_stock'] as $hook) {
    add_action($hook, function () {
        if (c36_bol_configured() && c36_bol_mode() === 'live' && !wp_next_scheduled('c36_bol_sync_soon')) {
            wp_schedule_single_event(time() + 2 * MINUTE_IN_SECONDS, 'c36_bol_sync_soon');
        }
    });
}
add_action('c36_bol_sync_soon', function () {
    c36_bol_run();
});

/* ---------- API ---------- */

function c36_bol_token()
{
    $t = get_transient('c36_bol_token');
    if ($t) {
        return $t;
    }
    $r = wp_remote_post('https://login.bol.com/token?grant_type=client_credentials', [
        'timeout' => 20,
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode(C36_BOL_CLIENT_ID . ':' . C36_BOL_CLIENT_SECRET),
            'Accept'        => 'application/json',
        ],
    ]);
    if (is_wp_error($r)) {
        throw new Exception('Token: ' . $r->get_error_message());
    }
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if (empty($j['access_token'])) {
        throw new Exception('Token geweigerd (HTTP ' . wp_remote_retrieve_response_code($r) . ')');
    }
    set_transient('c36_bol_token', $j['access_token'], max(60, (int) ($j['expires_in'] ?? 300) - 60));
    return $j['access_token'];
}

/** @return array [status, body (array of string)] */
function c36_bol_api($method, $path, $body = null, $accept = C36_BOL_V10)
{
    $args = [
        'method'  => $method,
        'timeout' => 30,
        'headers' => ['Authorization' => 'Bearer ' . c36_bol_token(), 'Accept' => $accept],
    ];
    if ($body !== null) {
        $args['headers']['Content-Type'] = C36_BOL_V10;
        $args['body'] = wp_json_encode($body);
    }
    $r = wp_remote_request(C36_BOL_API . $path, $args);
    if (is_wp_error($r)) {
        return [0, $r->get_error_message()];
    }
    $code = (int) wp_remote_retrieve_response_code($r);
    $raw = wp_remote_retrieve_body($r);
    $json = json_decode($raw, true);
    return [$code, $json === null ? $raw : $json];
}

/* ---------- Aanbod op bol (offer-export, asynchroon over meerdere rondes) ---------- */

/** Geeft de bekende bol-aanbiedingen terug (ean => [id, price, stock]) of null als de export nog loopt. */
function c36_bol_offers(array &$log)
{
    $offers = get_option('c36_bol_offers');
    $pending = get_option('c36_bol_export');

    if ($pending) {
        [$code, $st] = c36_bol_api('GET', '/shared/process-status/' . rawurlencode($pending['pid']));
        $status = is_array($st) ? ($st['status'] ?? '') : '';
        if ($status === 'SUCCESS' && !empty($st['entityId'])) {
            [$c2, $csv] = c36_bol_api('GET', '/retailer/offers/export/' . rawurlencode($st['entityId']), null, 'application/vnd.retailer.v10+csv');
            if ($c2 === 200 && is_string($csv)) {
                $offers = ['time' => time(), 'items' => c36_bol_parse_export($csv, $eo), 'economicOperatorId' => $eo];
                update_option('c36_bol_offers', $offers, false);
                $log['export'] = 'nieuw ingelezen: ' . count($offers['items']) . ' aanbiedingen';
            } else {
                $log['export'] = 'download mislukt (HTTP ' . $c2 . ')';
            }
            delete_option('c36_bol_export');
        } elseif ($status === 'FAILURE' || $status === 'TIMEOUT' || time() - $pending['time'] > HOUR_IN_SECONDS) {
            delete_option('c36_bol_export');
            $log['export'] = 'export mislukt (' . ($status ?: 'HTTP ' . $code) . ')';
        } else {
            $log['export'] = 'export loopt nog';
        }
    }

    $age = $offers ? time() - $offers['time'] : PHP_INT_MAX;
    if ($age > C36_BOL_EXPORT_MAX_AGE && !get_option('c36_bol_export')) {
        [$code, $st] = c36_bol_api('POST', '/retailer/offers/export', ['format' => 'CSV']);
        if (is_array($st) && !empty($st['processStatusId'])) {
            update_option('c36_bol_export', ['pid' => $st['processStatusId'], 'time' => time()], false);
            $log['export'] = ($log['export'] ?? '') . ' | nieuwe export aangevraagd';
        } else {
            $log['export'] = ($log['export'] ?? '') . ' | export aanvragen mislukt (HTTP ' . $code . ')';
        }
    }
    return $offers ?: null;
}

function c36_bol_parse_export($csv, &$economic_operator)
{
    $lines = preg_split('/\r\n|\n|\r/', trim($csv));
    $head = str_getcsv(array_shift($lines));
    $items = [];
    $eos = [];
    foreach ($lines as $line) {
        $row = array_combine($head, array_pad(str_getcsv($line), count($head), ''));
        if (!$row || empty($row['ean'])) {
            continue;
        }
        $items[$row['ean']] = [
            'id'    => $row['offerId'],
            'price' => (float) $row['bundlePricesPrice'],
            'stock' => (int) $row['stockAmount'],
        ];
        if (!empty($row['economicOperatorId'])) {
            $eos[$row['economicOperatorId']] = ($eos[$row['economicOperatorId']] ?? 0) + 1;
        }
    }
    arsort($eos);
    $economic_operator = (string) key($eos);
    return $items;
}

/* ---------- Gewenste stand uit de webshop ---------- */

/** ean => [price, stock, title, ref] voor alles wat volgens de regels op bol hoort. */
function c36_bol_wanted()
{
    do_action('wpml_switch_language', 'nl');
    $ids = wc_get_products(['status' => 'publish', 'limit' => -1, 'return' => 'ids', 'suppress_filters' => false]);
    $out = [];
    foreach ($ids as $id) {
        $lang = apply_filters('wpml_element_language_code', null, ['element_id' => $id, 'element_type' => 'product']);
        if ($lang && $lang !== 'nl') {
            continue;
        }
        $p = wc_get_product($id);
        if (!$p || $p->get_catalog_visibility() === 'hidden' || stripos($p->get_name(), 'trainingspak') !== false) {
            continue;
        }
        $children = $p->is_type('variable') ? $p->get_children() : [$id];
        foreach ($children as $vid) {
            $v = $vid === $id ? $p : wc_get_product($vid);
            if (!$v || $v->get_status() !== 'publish' || $v->get_regular_price() === '') {
                continue;
            }
            $ean = method_exists($v, 'get_global_unique_id') ? trim((string) $v->get_global_unique_id()) : '';
            if (!c36_bol_valid_gtin($ean) || !($v->get_image_id() ?: $p->get_image_id())) {
                continue;
            }
            $price = (float) $v->get_regular_price();
            if ($price < C36_BOL_CHEAP_LIMIT) {
                $price += C36_BOL_CHEAP_EXTRA;
            }
            $stock = $v->managing_stock() ? (int) $v->get_stock_quantity() : 0;
            $title = $p->get_name() . ($vid === $id ? '' : ' - ' . (function_exists('c36_feed_size') ? c36_feed_size($v) : $v->get_sku()));
            $out[$ean] = [
                'price' => round($price, 2),
                'stock' => $stock < C36_BOL_MIN_STOCK ? 0 : $stock,
                'title' => $title,
                'ref'   => (string) (get_post_meta($vid, '_c36_feed_id', true) ?: $v->get_sku()),
            ];
        }
    }
    return $out;
}

function c36_bol_valid_gtin($code)
{
    if (!preg_match('/^(\d{8}|\d{12,14})$/', $code)) {
        return false;
    }
    $digits = array_map('intval', str_split(strrev($code)));
    $sum = 0;
    foreach ($digits as $i => $d) {
        if ($i === 0) {
            continue;
        }
        $sum += $d * ($i % 2 ? 3 : 1);
    }
    return (10 - $sum % 10) % 10 === $digits[0];
}

/* ---------- Eén ronde ---------- */

function c36_bol_run($force_mode = null)
{
    $mode = $force_mode ?: c36_bol_mode();
    if (!c36_bol_configured() || $mode === 'off' || !function_exists('wc_get_products')) {
        return null;
    }
    if (get_transient('c36_bol_lock')) {
        return ['skipped' => 'vorige ronde loopt nog'];
    }
    set_transient('c36_bol_lock', 1, 5 * MINUTE_IN_SECONDS);

    $log = ['time' => current_time('mysql'), 'mode' => $mode, 'changes' => [], 'errors' => []];
    try {
        c36_bol_check_processes($log);
        $offers = c36_bol_offers($log);
        if (!$offers) {
            $log['note'] = 'nog geen bol-aanbod bekend, wacht op export';
        } else {
            $wanted = c36_bol_wanted();
            $items = $offers['items'];
            $sent = 0;
            $pids = [];
            $stop = false;

            // Bestaande aanbiedingen bijwerken; aanbiedingen zonder passend product → voorraad 0.
            foreach ($items as $ean => $o) {
                if ($stop) {
                    break;
                }
                $w = $wanted[$ean] ?? ['price' => $o['price'], 'stock' => 0, 'title' => '(niet meer in webshop)'];
                if (empty($o['id'])) {
                    continue; // net aangemaakt, nog geen offerId bekend
                }
                if (abs($w['price'] - $o['price']) >= 0.005) {
                    $log['changes'][] = ['ean' => $ean, 'title' => $w['title'], 'field' => 'prijs', 'from' => $o['price'], 'to' => $w['price']];
                    if ($mode === 'live') {
                        [$code, $res] = c36_bol_api('PUT', '/retailer/offers/' . rawurlencode($o['id']) . '/price', [
                            'pricing' => ['bundlePrices' => [['quantity' => 1, 'unitPrice' => $w['price']]]],
                        ]);
                        $stop = c36_bol_after_send($code, $res, $ean, 'prijs', $log, $pids);
                        if ($code === 202) {
                            $items[$ean]['price'] = $w['price'];
                        }
                        $sent++;
                    }
                }
                if (!$stop && $w['stock'] !== $o['stock']) {
                    $log['changes'][] = ['ean' => $ean, 'title' => $w['title'], 'field' => 'voorraad', 'from' => $o['stock'], 'to' => $w['stock']];
                    if ($mode === 'live') {
                        [$code, $res] = c36_bol_api('PUT', '/retailer/offers/' . rawurlencode($o['id']) . '/stock', [
                            'amount' => $w['stock'], 'managedByRetailer' => false,
                        ]);
                        $stop = c36_bol_after_send($code, $res, $ean, 'voorraad', $log, $pids);
                        if ($code === 202) {
                            $items[$ean]['stock'] = $w['stock'];
                        }
                        $sent++;
                    }
                }
            }

            // Nieuwe aanbiedingen voor producten met voldoende voorraad die nog niet op bol staan.
            foreach ($wanted as $ean => $w) {
                if ($stop || isset($items[$ean]) || $w['stock'] < 1) {
                    continue;
                }
                $log['changes'][] = ['ean' => $ean, 'title' => $w['title'], 'field' => 'nieuwe aanbieding', 'from' => null, 'to' => $w['price'] . ' / ' . $w['stock']];
                if ($mode === 'live') {
                    $body = [
                        'ean'               => $ean,
                        'condition'         => ['name' => 'NEW'],
                        'reference'         => $w['ref'],
                        'onHoldByRetailer'  => false,
                        'unknownProductTitle' => mb_substr($w['title'], 0, 500),
                        'pricing'           => ['bundlePrices' => [['quantity' => 1, 'unitPrice' => $w['price']]]],
                        'stock'             => ['amount' => $w['stock'], 'managedByRetailer' => false],
                        'fulfilment'        => ['method' => 'FBR', 'deliveryCode' => C36_BOL_DELIVERY],
                    ];
                    if (!empty($offers['economicOperatorId'])) {
                        $body['economicOperatorId'] = $offers['economicOperatorId'];
                    }
                    [$code, $res] = c36_bol_api('POST', '/retailer/offers', $body);
                    $stop = c36_bol_after_send($code, $res, $ean, 'nieuwe aanbieding', $log, $pids);
                    if ($code === 202) {
                        $items[$ean] = ['id' => '', 'price' => $w['price'], 'stock' => $w['stock']];
                    }
                    $sent++;
                }
            }

            if ($mode === 'live') {
                $offers['items'] = $items;
                update_option('c36_bol_offers', $offers, false);
                if ($pids) {
                    update_option('c36_bol_pids', array_slice(array_merge((array) get_option('c36_bol_pids', []), $pids), -100), false);
                }
            }
            $log['counts'] = [
                'op_bol' => count($items), 'in_webshop' => count($wanted), 'wijzigingen' => count($log['changes']), 'verstuurd' => $sent,
                'aanbod_van' => wp_date('Y-m-d H:i', $offers['time']),
            ];
        }
    } catch (Throwable $e) {
        $log['errors'][] = $e->getMessage();
    }
    delete_transient('c36_bol_lock');

    if (count($log['changes']) > 60) {
        $log['changes_total'] = count($log['changes']);
        $log['changes'] = array_slice($log['changes'], 0, 60);
    }
    $all = (array) get_option('c36_bol_log', []);
    $all[] = $log;
    update_option('c36_bol_log', array_slice($all, -50), false);
    return $log;
}

/** Na een verzoek: fouten loggen, processStatusId bewaren. Geeft true terug als de ronde moet stoppen (rate limit). */
function c36_bol_after_send($code, $res, $ean, $what, array &$log, array &$pids)
{
    if ($code === 202 && is_array($res) && !empty($res['processStatusId'])) {
        $pids[] = ['pid' => $res['processStatusId'], 'ean' => $ean, 'what' => $what, 'time' => time()];
        return false;
    }
    $msg = is_array($res) ? ($res['detail'] ?? $res['title'] ?? wp_json_encode($res)) : (string) $res;
    $log['errors'][] = "$ean $what: HTTP $code " . mb_substr($msg, 0, 300);
    return $code === 429;
}

/** Uitkomst van eerder verstuurde wijzigingen nalopen (bol verwerkt ze asynchroon). */
function c36_bol_check_processes(array &$log)
{
    $pids = (array) get_option('c36_bol_pids', []);
    if (!$pids) {
        return;
    }
    $keep = [];
    foreach (array_slice($pids, 0, 40) as $p) {
        [$code, $st] = c36_bol_api('GET', '/shared/process-status/' . rawurlencode($p['pid']));
        $status = is_array($st) ? ($st['status'] ?? '') : '';
        if ($status === 'PENDING' && time() - $p['time'] < HOUR_IN_SECONDS) {
            $keep[] = $p;
        } elseif ($status !== 'SUCCESS') {
            $log['errors'][] = $p['ean'] . ' ' . $p['what'] . ': ' . ($status ?: 'HTTP ' . $code) . ' ' . mb_substr((string) ($st['errorMessage'] ?? ''), 0, 300);
        }
    }
    update_option('c36_bol_pids', array_merge($keep, array_slice($pids, 40)), false);
}

/* ---------- Beheer via REST ---------- */

add_action('rest_api_init', function () {
    $can = function () {
        return current_user_can('manage_woocommerce');
    };
    register_rest_route('c36/v1', '/bol/status', [
        'methods' => 'GET', 'permission_callback' => $can,
        'callback' => function ($req) {
            $offers = get_option('c36_bol_offers');
            return [
                'configured' => c36_bol_configured(),
                'mode'       => c36_bol_mode(),
                'next_run'   => ($t = wp_next_scheduled(C36_BOL_HOOK)) ? wp_date('Y-m-d H:i:s', $t) : null,
                'offers'     => $offers ? ['count' => count($offers['items']), 'time' => wp_date('Y-m-d H:i', $offers['time'])] : null,
                'export_pending' => (bool) get_option('c36_bol_export'),
                'log'        => array_slice((array) get_option('c36_bol_log', []), -max(1, (int) ($req['n'] ?? 5))),
            ];
        },
    ]);
    register_rest_route('c36/v1', '/bol/run', [
        'methods' => 'POST', 'permission_callback' => $can,
        'callback' => function ($req) {
            // Handmatige ronde; 'dry' => true dwingt een proefronde af, ook als de modus live is.
            return c36_bol_run(!empty($req['dry']) ? 'dry' : null);
        },
    ]);
    register_rest_route('c36/v1', '/bol/mode', [
        'methods' => 'POST', 'permission_callback' => $can,
        'callback' => function ($req) {
            $m = (string) $req['mode'];
            if (!in_array($m, ['off', 'dry', 'live'], true)) {
                return new WP_Error('c36_bol_mode', 'Modus moet off, dry of live zijn', ['status' => 400]);
            }
            update_option('c36_bol_mode', $m, false);
            if ($m === 'off') {
                wp_clear_scheduled_hook(C36_BOL_HOOK);
            }
            return ['mode' => $m];
        },
    ]);
});
