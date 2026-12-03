<?php
/**
 * The coin picker: one radio card per accepted coin, with its logo and a small
 * network badge (USDT with a Tron or an Ethereum badge). Used in the checkout
 * payment box and on the order-pay page.
 *
 * Accessible by construction: real radio inputs in a fieldset with a legend, so
 * arrow keys move between coins and screen readers announce "Tether USDT, Tron
 * (TRC-20), radio, 3 of 7". The logos are decorative (alt="").
 *
 * Layouts (setting "Coin picker layout"): grid of cards, list, or a compact
 * <select>. With "Group coins at checkout" the cards sit under category
 * headings. Above 8 coins a search box filters them (assets/js/receivify-picker.js,
 * by the data-receivify-* attributes — keep them in an override).
 *
 * Restyle with the --receivify-* CSS variables (see assets/css/receivify-checkout.css).
 *
 * OVERRIDE: copy to yourtheme/woocommerce/receivify/coin-options.php. Keep the
 * input name and values (Receivify tickers such as `btc` or `usdt_tron`).
 *
 * @var array  $cards     each: id, label, symbol, name, network, logo, chain_logo, group, search
 * @var string $name      the radio input name
 * @var string $selected  ticker checked initially ('' = none)
 * @var string $legend
 * @var string $layout    grid|list|compact
 * @var array  $groups    [] = no grouping; else each: id, label, cards
 * @var bool   $search    show the search box
 * @var string $classes   classes for the fieldset
 *
 * @version 1.4.0
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$layout = isset($layout) ? $layout : 'grid';
$groups = !empty($groups) ? $groups : array(array('id' => '', 'label' => '', 'cards' => $cards));
$search = !empty($search);
$classes = !empty($classes) ? $classes : 'receivify-coins';
?>
<fieldset class="<?php echo esc_attr($classes); ?>" data-receivify-picker>
    <legend class="receivify-coins__legend"><?php echo esc_html($legend); ?></legend>

    <?php if ($layout === 'compact') : ?>
        <label class="screen-reader-text" for="<?php echo esc_attr($name); ?>-select"><?php echo esc_html($legend); ?></label>
        <select class="receivify-coins__select" id="<?php echo esc_attr($name); ?>-select" name="<?php echo esc_attr($name); ?>" <?php echo $selected === '' ? 'required' : ''; ?>>
            <?php if ($selected === '') : ?>
                <option value="" selected disabled><?php esc_html_e('Choose a coin…', 'receivify-payments'); ?></option>
            <?php endif; ?>
            <?php foreach ($groups as $group) : ?>
                <?php if ($group['label'] !== '') : ?><optgroup label="<?php echo esc_attr($group['label']); ?>"><?php endif; ?>
                <?php foreach ($group['cards'] as $c) : ?>
                    <option value="<?php echo esc_attr($c['id']); ?>" <?php selected($c['id'], $selected); ?>><?php echo esc_html($c['label']); ?></option>
                <?php endforeach; ?>
                <?php if ($group['label'] !== '') : ?></optgroup><?php endif; ?>
            <?php endforeach; ?>
        </select>
    <?php else : ?>
        <?php if ($search) : ?>
            <input type="search" class="receivify-coins__search" data-receivify-coin-search
                   placeholder="<?php esc_attr_e('Search coins or networks…', 'receivify-payments'); ?>"
                   aria-label="<?php esc_attr_e('Search coins', 'receivify-payments'); ?>">
        <?php endif; ?>
        <?php foreach ($groups as $group) : ?>
            <div class="receivify-coins__group" <?php echo $group['id'] !== '' ? 'data-receivify-group' : ''; ?>>
                <?php if ($group['label'] !== '') : ?>
                    <p class="receivify-coins__group-title"><?php echo esc_html($group['label']); ?></p>
                <?php endif; ?>
                <div class="receivify-coins__grid">
                    <?php foreach ($group['cards'] as $c) : ?>
                        <label class="receivify-coin" data-receivify-search="<?php echo esc_attr(isset($c['search']) ? $c['search'] : strtolower($c['symbol'] . ' ' . $c['network'])); ?>">
                            <input class="receivify-coin__input" type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($c['id']); ?>" <?php checked($c['id'], $selected); ?> <?php echo $selected === '' ? 'required' : ''; ?>>
                            <span class="receivify-coin__icon" aria-hidden="true">
                                <?php if ($c['logo']) : ?>
                                    <img class="receivify-coin__logo" src="<?php echo esc_url($c['logo']); ?>" alt="" width="32" height="32" loading="lazy" decoding="async">
                                <?php else : ?>
                                    <span class="receivify-coin__logo receivify-coin__logo--text"><?php echo esc_html(substr($c['symbol'], 0, 1)); ?></span>
                                <?php endif; ?>
                                <?php if ($c['chain_logo']) : ?>
                                    <img class="receivify-coin__badge" src="<?php echo esc_url($c['chain_logo']); ?>" alt="" width="16" height="16" loading="lazy" decoding="async">
                                <?php endif; ?>
                            </span>
                            <span class="receivify-coin__text">
                                <span class="receivify-coin__symbol"><?php echo esc_html($c['symbol']); ?></span>
                                <span class="receivify-coin__name"><?php echo esc_html($c['name']); ?></span>
                                <span class="receivify-coin__network"><?php echo esc_html($c['network']); ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if ($search) : ?>
            <p class="receivify-coins__empty" data-receivify-empty hidden><?php esc_html_e('No coin matches.', 'receivify-payments'); ?></p>
        <?php endif; ?>
    <?php endif; ?>
</fieldset>
