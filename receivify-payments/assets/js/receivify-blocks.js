/**
 * Registers Receivify with the WooCommerce block checkout, with the same coin
 * picker as the classic checkout: radio cards with each coin's logo and a small
 * network badge, from the coins the store owner enabled. The choice is sent as
 * payment data `receivify_coin`; the gateway re-validates it server-side.
 *
 * Mirrors the classic picker's appearance settings (includes/class-wc-receivify-blocks.php
 * passes them): layout (grid / list / compact dropdown), logos, badges, full
 * names, category groups, a search box above 8 coins, the theme and
 * .receivify-scope wrapper (CSS variables + custom CSS), the place-order button
 * label and the gateway icon. canMakePayment applies the min/max total,
 * currency, country and shipping-method limits (the Store API re-checks them).
 *
 * No build step: plain ES5 against the globals WooCommerce and WordPress
 * already load. Logos are bundled in the plugin (assets/coins, assets/chains).
 */
(function () {
  var wc = window.wc || {};
  var registry = wc.wcBlocksRegistry;
  var wcSettings = wc.wcSettings;
  var element = window.wp && window.wp.element;
  if (!registry || !wcSettings || !element) return;

  var h = element.createElement;
  var settings = wcSettings.getPaymentMethodData('receivify', {}) || {};
  var decode = (window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities) || function (s) { return s; };
  var title = decode(settings.title || 'Pay with crypto');
  var description = decode(settings.description || '');
  var coins = Array.isArray(settings.coins) ? settings.coins : [];
  var legend = decode(settings.legend || 'Pay with');
  var layout = settings.layout === 'list' || settings.layout === 'compact' ? settings.layout : 'grid';
  var i18n = settings.i18n || {};
  var rules = settings.rules || {};
  var icons = Array.isArray(settings.icons) ? settings.icons : [];

  /** Cards grouped by category, in the server's group order; one unnamed group when grouping is off. */
  function groupCoins(list) {
    if (!settings.group) return [{ id: '', label: '', coins: list }];
    var out = [];
    (settings.groups || []).forEach(function (g) {
      var inGroup = list.filter(function (c) { return c.group === g.id; });
      if (inGroup.length) out.push({ id: g.id, label: decode(g.label), coins: inGroup });
    });
    return out;
  }

  function matches(c, words) {
    var hay = String(c.search || (c.symbol + ' ' + c.network)).toLowerCase();
    for (var i = 0; i < words.length; i++) if (words[i] && hay.indexOf(words[i]) === -1) return false;
    return true;
  }

  function CoinCard(props) {
    var c = props.coin;
    return h('label', { className: 'receivify-coin' },
      h('input', {
        className: 'receivify-coin__input', type: 'radio', name: 'receivify_coin_block',
        value: c.id, checked: props.checked,
        onChange: function () { props.onSelect(c.id); },
      }),
      h('span', { className: 'receivify-coin__icon', 'aria-hidden': 'true' },
        c.logo
          ? h('img', { className: 'receivify-coin__logo', src: c.logo, alt: '', width: 32, height: 32, loading: 'lazy', decoding: 'async' })
          : h('span', { className: 'receivify-coin__logo receivify-coin__logo--text' }, String(c.symbol || '?').charAt(0)),
        c.chain_logo
          ? h('img', { className: 'receivify-coin__badge', src: c.chain_logo, alt: '', width: 16, height: 16, loading: 'lazy', decoding: 'async' })
          : null
      ),
      h('span', { className: 'receivify-coin__text' },
        h('span', { className: 'receivify-coin__symbol' }, c.symbol),
        h('span', { className: 'receivify-coin__name' }, c.name),
        h('span', { className: 'receivify-coin__network' }, c.network)
      )
    );
  }

  function Picker(props) {
    var queryState = element.useState('');
    var query = queryState[0];
    var setQuery = queryState[1];
    var groups = groupCoins(coins);

    if (layout === 'compact') {
      return h('fieldset', { className: settings.pickerClass || 'receivify-coins' },
        h('legend', { className: 'receivify-coins__legend' }, legend),
        h('select', {
          className: 'receivify-coins__select', value: props.selected, 'aria-label': legend,
          onChange: function (e) { props.onSelect(e.target.value); },
        }, groups.map(function (g) {
          var options = g.coins.map(function (c) { return h('option', { key: c.id, value: c.id }, decode(c.label)); });
          return g.label ? h('optgroup', { key: g.id, label: g.label }, options) : options;
        }))
      );
    }

    var words = query.toLowerCase().replace(/^\s+|\s+$/g, '').split(/\s+/);
    var shown = 0;
    var body = groups.map(function (g) {
      var visible = g.coins.filter(function (c) { return matches(c, words); });
      shown += visible.length;
      if (!visible.length) return null;
      return h('div', { key: g.id || 'all', className: 'receivify-coins__group' },
        g.label ? h('p', { className: 'receivify-coins__group-title' }, g.label) : null,
        h('div', { className: 'receivify-coins__grid' },
          visible.map(function (c) {
            return h(CoinCard, { key: c.id, coin: c, checked: props.selected === c.id, onSelect: props.onSelect });
          })
        )
      );
    });

    return h('fieldset', { className: settings.pickerClass || 'receivify-coins' },
      h('legend', { className: 'receivify-coins__legend' }, legend),
      coins.length > 8
        ? h('input', {
            type: 'search', className: 'receivify-coins__search', value: query,
            placeholder: decode(i18n.search || 'Search coins or networks…'), 'aria-label': decode(i18n.search || 'Search coins'),
            onChange: function (e) { setQuery(e.target.value); },
            onKeyDown: function (e) { if (e.key === 'Enter') e.preventDefault(); },
          })
        : null,
      body,
      shown === 0 ? h('p', { className: 'receivify-coins__empty' }, decode(i18n.noMatch || 'No coin matches.')) : null
    );
  }

  var Content = function (props) {
    var state = element.useState(coins.length ? coins[0].id : '');
    var selected = state[0];
    var setSelected = state[1];
    var reg = props && props.eventRegistration;
    var responseTypes = props && props.emitResponse && props.emitResponse.responseTypes;

    // Hand the chosen coin to the Store API when the order is placed.
    element.useEffect(function () {
      if (!reg || !reg.onPaymentSetup || !coins.length) return undefined;
      return reg.onPaymentSetup(function () {
        if (!selected) {
          return { type: responseTypes ? responseTypes.ERROR : 'error', message: decode(i18n.choose || 'Please choose a coin to pay with.') };
        }
        return {
          type: responseTypes ? responseTypes.SUCCESS : 'success',
          meta: { paymentMethodData: { receivify_coin: selected } },
        };
      });
    }, [reg, selected]);

    return h('div', { className: settings.scopeClass || 'receivify-scope' },
      description ? h('p', null, description) : null,
      coins.length ? h(Picker, { selected: selected, onSelect: setSelected }) : null
    );
  };

  // The editor preview: the same cards, nothing wired to submit.
  var Edit = function () { return h(Content, {}); };

  var Label = function () {
    return h('span', { className: 'receivify-label', style: { display: 'inline-flex', alignItems: 'center', gap: '6px' } },
      title,
      icons.length
        ? h('span', { className: 'receivify-label__icons', style: { display: 'inline-flex', gap: '2px' } },
            icons.map(function (src) { return h('img', { key: src, src: src, alt: '', style: { height: '24px', width: 'auto', borderRadius: icons.length > 1 ? '50%' : '0' } }); }))
        : null
    );
  };

  /** The merchant's limits, against what the block checkout knows about the cart. */
  function canMakePayment(args) {
    try {
      var totals = (args && args.cartTotals) || {};
      var minor = parseInt(totals.currency_minor_unit, 10) || 0;
      var total = totals.total_price != null ? parseInt(totals.total_price, 10) / Math.pow(10, minor) : null;
      if (total !== null && rules.min !== '' && rules.min != null && total < parseFloat(rules.min)) return false;
      if (total !== null && rules.max !== '' && rules.max != null && total > parseFloat(rules.max)) return false;
      if (rules.currencies && rules.currencies.length && totals.currency_code && rules.currencies.indexOf(totals.currency_code) === -1) return false;
      var billing = (args && (args.billingAddress || args.billingData)) || {};
      if (rules.countries && rules.countries.length && billing.country && rules.countries.indexOf(billing.country) === -1) return false;
      var chosen = (args && args.selectedShippingMethods) || [];
      if (rules.shipping && rules.shipping.length && chosen.length) {
        var ok = chosen.some(function (rate) { return rules.shipping.indexOf(String(rate).split(':')[0]) !== -1; });
        if (!ok) return false;
      }
    } catch (err) { /* never block checkout on a script error; the server re-checks */ }
    return true;
  }

  var method = {
    name: 'receivify',
    label: h(Label, null),
    ariaLabel: title,
    content: h(Content, null),
    edit: h(Edit, null),
    canMakePayment: canMakePayment,
    supports: { features: settings.supports || ['products'] },
  };
  if (settings.buttonLabel) method.placeOrderButtonLabel = decode(settings.buttonLabel);
  registry.registerPaymentMethod(method);
})();
