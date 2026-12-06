<?php
/**
 * Plugin Name: 36 Cycling – Feeds voor Facebook en Google
 * Description: Vervangt de Facebook- en Google-kanalen van Channable. Twee feeds (Google-RSS), gebouwd uit dezelfde gegevens en met
 *              dezelfde id's als de basisfeed (36cycling-feed.php), met de regels die in Channable stonden:
 *              /productfeed-facebook.xml – voor de Facebook-catalogus (geplande ophaling);
 *              /productfeed-google.xml   – voor Merchant Center (geplande ophaling); uitverkochte maten weggelaten.
 *              Titel "merk - naam - Maat X", producttype en kleur uit de titel, echte beschikbaarheid, Google-categorie,
 *              extra afbeeldingen als losse velden, GTIN of identifier_exists = no, mondkapjes/trainingspakken weg.
 *              15 minuten in de cache; opnieuw opgebouwd zodra een product of voorraad wijzigt.
 *              Zie Obsidian 36/Website/Channable (vervangen).md.
 * Author: 36cycling
 */

if (!defined('ABSPATH')) {
    exit;
}

const C36_CH_FEEDS = ['/productfeed-facebook.xml' => 'facebook', '/productfeed-google.xml' => 'google'];
const C36_CH_SHIPPING_NL = '7.95 EUR'; // vast tarief Nederland (WooCommerce-zone "Binnen Nederland", incl. btw)
const C36_CH_EXCLUDE_IDS = ['6560', '6565', '6563', '6529', '6473']; // uit Channable ("id bevat")

add_action('wp_loaded', function () {
    $path = strtolower(rtrim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/'));
    if (!isset(C36_CH_FEEDS[$path]) || !function_exists('wc_get_products') || !function_exists('c36_feed_id')) {
        return;
    }
    $channel = C36_CH_FEEDS[$path];
    $key = 'c36_feed_' . $channel;
    $xml = get_transient($key);
    if ($xml === false) {
        $xml = c36_ch_build($channel);
        set_transient($key, $xml, 15 * MINUTE_IN_SECONDS);
    }
    nocache_headers();
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('X-Robots-Tag: noindex');
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
    exit;
});

foreach ([
    'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_update_product_variation',
    'woocommerce_delete_product', 'woocommerce_trash_product', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock',
] as $hook) {
    add_action($hook, function () {
        delete_transient('c36_feed_facebook');
        delete_transient('c36_feed_google');
    });
}

/** Zelfde doorloop (en dus dezelfde id's) als c36_feed_build() in 36cycling-feed.php. */
function c36_ch_rows()
{
    do_action('wpml_switch_language', 'nl');
    $ids = wc_get_products([
        'status' => 'publish', 'limit' => -1, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => false,
    ]);
    $rows = [];
    $used = [];
    foreach ($ids as $id) {
        $lang = apply_filters('wpml_element_language_code', null, ['element_id' => $id, 'element_type' => 'product']);
        if ($lang && $lang !== 'nl') {
            continue;
        }
        $p = wc_get_product($id);
        if (!$p || $p->get_catalog_visibility() === 'hidden') {
            continue;
        }
        $base = [
            'gender'      => metadata_exists('post', $id, '_c36_feed_gender') ? get_post_meta($id, '_c36_feed_gender', true) : c36_feed_gender($p),
            'name'        => $p->get_name(),
            'description' => c36_feed_text($p->get_description() ?: $p->get_short_description()),
            'link'        => get_permalink($id),
            'gallery'     => array_values(array_filter(array_map('wp_get_attachment_url', $p->get_gallery_image_ids()))),
        ];
        $children = $p->is_type('variable') ? $p->get_children() : [$id];
        foreach ($children as $vid) {
            $v = $vid === $id ? $p : wc_get_product($vid);
            if (!$v || ($vid !== $id && $v->get_status() !== 'publish') || $v->get_regular_price() === '') {
                continue;
            }
            $variable = $vid !== $id;
            $rows[] = $base + [
                'id'    => c36_feed_id($vid, $v->get_sku(), $used),
                'group' => $variable ? (get_post_meta($id, '_c36_feed_group', true) ?: ($p->get_sku() ?: (string) $id)) : null,
                'size'  => $variable ? c36_feed_size($v) : '',
                'image' => (string) wp_get_attachment_url($v->get_image_id() ?: $p->get_image_id()),
                'ean'   => method_exists($v, 'get_global_unique_id') ? trim((string) $v->get_global_unique_id()) : '',
                'price' => (float) $v->get_regular_price(),
                'sale'  => $v->is_on_sale() && $v->get_sale_price() !== '' ? (float) $v->get_sale_price() : null,
                'stock' => $v->managing_stock() ? (int) $v->get_stock_quantity() : 0,
            ];
        }
    }
    return $rows;
}

function c36_ch_build($channel)
{
    $google = $channel === 'google';
    $brand = $google ? '36 Cycling' : '36Cycling';
    $nl = chr(10);
    $out = [];
    foreach (c36_ch_rows() as $r) {
        if (preg_match('/mondkapje|trainingspak/i', $r['name'])) {
            continue;
        }
        foreach (C36_CH_EXCLUDE_IDS as $x) {
            if (strpos($r['id'], $x) !== false) {
                continue 2;
            }
        }
        if ($google && $r['stock'] < 1) {
            continue;
        }
        $title = $r['name'];
        if (stripos($title, 'Roompot') === false) {
            // Zoals Channable: eerst het merk ervoor, dan " - Slider" eruit ("Slider - Wielershirt" → "36Cycling - Wielershirt").
            $title = str_replace(' - Slider', '', $brand . ' - ' . $title);
        }
        if ($r['size'] !== '') {
            $title .= ' - Maat ' . $r['size'];
        }
        $type = c36_ch_product_type($r['name']);
        $gtin_ok = preg_match('/^\d{12,14}$/', $r['ean']);
        $gallery = array_slice(array_values(array_diff($r['gallery'], [$r['image']])), 0, 10);
        $gender = ['Man' => 'male', 'Vrouw' => 'female'][$r['gender']] ?? 'unisex';

        $f = [];
        $f[] = ['id', $r['id']];
        if ($r['group']) {
            $f[] = ['item_group_id', $r['group']];
        }
        $f[] = ['title', mb_substr($title, 0, 150)];
        $f[] = ['description', mb_substr($r['description'] ?: $r['name'], 0, 5000)];
        $f[] = ['link', $r['link']];
        $f[] = ['image_link', $r['image']];
        foreach ($gallery as $g) {
            $f[] = ['additional_image_link', $g];
        }
        $f[] = ['brand', $brand];
        $f[] = ['condition', 'new'];
        $f[] = ['availability', $r['stock'] >= 1 ? 'in stock' : 'out of stock'];
        $f[] = ['price', number_format($r['price'], 2, '.', '') . ' EUR'];
        if ($r['sale'] !== null && $r['sale'] < $r['price']) {
            $f[] = ['sale_price', number_format($r['sale'], 2, '.', '') . ' EUR'];
        }
        if ($gtin_ok) {
            $f[] = ['gtin', $r['ean']];
        } else {
            $f[] = ['identifier_exists', 'no'];
        }
        $f[] = ['google_product_category', c36_ch_category($r['name'])];
        if ($type !== '') {
            $f[] = ['product_type', $type];
        }
        if (($color = c36_ch_color($r['name'])) !== '') {
            $f[] = ['color', $color];
        }
        if ($r['size'] !== '') {
            $f[] = ['size', $r['size']];
        }
        $f[] = ['gender', $gender];
        $f[] = ['age_group', 'adult'];
        if ($google && ($mat = c36_ch_material($type)) !== '') {
            $f[] = ['material', $mat];
        }
        if ($google) {
            $f[] = ['quantity', max(0, $r['stock'])];
        }

        $item = '    <item>' . $nl;
        foreach ($f as [$k, $v]) {
            $item .= "      <g:$k>" . c36_feed_esc((string) $v) . "</g:$k>$nl";
        }
        $item .= '      <g:shipping>' . $nl
            . '        <g:country>NL</g:country>' . $nl
            . '        <g:service>Standaard</g:service>' . $nl
            . '        <g:price>' . C36_CH_SHIPPING_NL . '</g:price>' . $nl
            . '      </g:shipping>' . $nl
            . '    </item>' . $nl;
        $out[] = $item;
    }
    return '<?xml version="1.0" encoding="UTF-8"?>' . $nl
        . '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">' . $nl
        . '  <channel>' . $nl
        . '    <title>36 Cycling – ' . ($google ? 'Google Shopping' : 'Facebook') . '</title>' . $nl
        . '    <link>' . c36_feed_esc(home_url('/')) . '</link>' . $nl
        . '    <description>Productfeed 36 Cycling</description>' . $nl
        . implode('', $out)
        . '  </channel>' . $nl
        . '</rss>' . $nl;
}

/** Eerste trefwoord in de titel bepaalt de waarde (volgorde als in Channable). */
function c36_ch_first_match($title, array $map)
{
    $t = mb_strtolower($title);
    foreach ($map as $needle => $value) {
        if (mb_strpos($t, $needle) !== false) {
            return $value;
        }
    }
    return '';
}

function c36_ch_product_type($title)
{
    return c36_ch_first_match($title, [
        'wielershirt' => 'Wielershirt', 't-shirt' => 'T-shirt', 'shirt' => 'Wielershirt', 'lange wielerbroek' => 'Wielerbroek',
        'wielerbroek' => 'Wielerbroek', 'fietsbroek' => 'Wielerbroek', 'regenjack' => 'Jack', 'wielerjack' => 'Jack',
        'windstopper' => 'Windstopper', 'windjack' => 'Jack', 'jacket' => 'Jack', 'jack' => 'Jack', 'trainingspak' => 'Trainingspak',
        'overschoen' => 'Overschoenen', 'teenwarmer' => 'Teenwarmers', 'handschoen' => 'Handschoenen', 'bag' => 'Tas',
        'nekwarmer' => 'Nekwarmer', 'wielerpet' => 'Wielerpet', 'armstuk' => 'Armstukken', 'beenstuk' => 'Beenstukken',
        'zonnebril' => 'Zonnebril', 'fietsbril' => 'Fietsbril', 'triathlonpak' => 'Triathlonpak', 'shorts' => 'Shorts',
        'sok' => 'Sokken', 'muts' => 'Muts',
    ]);
}

function c36_ch_color($title)
{
    return c36_ch_first_match($title, [
        'grijs' => 'Grijs', 'zwart' => 'Zwart', 'blauw' => 'Blauw', 'wit' => 'Wit', 'rood' => 'Rood', 'groen' => 'Groen',
        'paars' => 'Paars', 'oranje' => 'Oranje', 'geel' => 'Geel', 'bruin' => 'Bruin', 'petrol' => 'Blauw', 'lil' => 'Paars',
        'bordeaux' => 'Rood', 'creme' => 'Beige', 'roze' => 'Roze', 'camo' => 'Camo', 'navy' => 'Blauw', 'grey' => 'Grijs',
        'black' => 'Zwart',
    ]);
}

function c36_ch_material($type)
{
    return [
        'Wielerbroek' => 'Polyamide/Elastaan', 'Sokken' => 'Polyamide/Elastaan', 'Wielershirt' => 'Polyester/Elastaan',
        'Jack' => 'Polyester/Elastaan', 'Windstopper' => 'Polyester/Elastaan', 'Handschoenen' => 'Polyester/Elastaan',
        'Overschoenen' => 'Polyester/Neopreen', 'Teenwarmers' => 'Polyamide/Elastaan', 'Armstukken' => 'Polyamide/Elastaan',
        'Beenstukken' => 'Polyamide/Elastaan', 'Wielerpet' => 'Polyester/Elastaan', 'Muts' => 'Polyester/Elastaan',
        'Triathlonpak' => 'Polyester/Elastaan', 'Tas' => 'Nylon',
    ][$type] ?? '';
}

/** Google-productcategorie (Nederlandse taxonomie, zoals Channable die gebruikte). */
function c36_ch_category($title)
{
    $fk = 'Kleding en accessoires > Kleding > Kleding voor actieve bezigheden > Sportieve fietskleding';
    $acc = 'Sportartikelen > Buitenrecreatie > Fietsen (sport) > Fietskleding en -accessoires';
    return c36_ch_first_match($title, [
        'ipad' => 'Elektronica > Accessoires voor elektronica > Computeronderdelen > Onderdelen voor tablets > Behuizingen en shells voor tablets',
        't-shirt' => 'Kleding en accessoires > Kleding > Kleding voor actieve bezigheden',
        'lange wielerbroek' => $fk . ' > Lange fietsbroeken', 'lange dames fietsbroek' => $fk . ' > Lange fietsbroeken',
        'lange fietsbroek' => $fk . ' > Lange fietsbroeken',
        'wielerbroek' => $fk . ' > Korte fietsbroeken en fietsondergoed', 'fietsbroek' => $fk . ' > Korte fietsbroeken en fietsondergoed',
        'ondershirt' => $fk . ' > Korte fietsbroeken en fietsondergoed',
        'sok' => 'Kleding en accessoires > Kleding > Ondergoed en sokken > Sokken',
        'handschoen' => $acc . ' > Fietshandschoenen',
        'overschoen' => $acc . ' > Fietsoverschoenen',
        'armstuk' => 'Kleding en accessoires > Kledingaccessoires > Armwarmers',
        'beenstuk' => 'Kleding en accessoires > Kledingaccessoires > Beenwarmers',
        'nekwarmer' => 'Kleding en accessoires > Kledingaccessoires > Nekwarmers',
        'fietsbril' => $acc, 'zonnebril' => $acc, 'teenwarmer' => $acc, 'wielerpet' => $acc, 'muts' => $acc,
        'bag' => 'Sportartikelen > Buitenrecreatie > Fietsen (sport) > Fietsaccessoires',
        'tas' => 'Sportartikelen > Buitenrecreatie > Fietsen (sport) > Fietsaccessoires',
        'triathlon' => 'Kleding en accessoires > Kleding',
    ]) ?: $fk;
}
