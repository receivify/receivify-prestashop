{*
  Receivify for PrestaShop — the coin picker inside the payment option.

  One radio card per accepted coin: the coin's logo, a small network badge
  (USDT with a Tron or an Ethereum badge), the symbol and the network. Real
  radios in a fieldset with a legend, so it works with the keyboard and screen
  readers. Logos are bundled in views/assets/ (never loaded from Receivify).
  Restyle with the --receivify-* CSS variables (views/assets/receivify-coins.css),
  the module's "Checkout appearance" settings, or its Custom CSS box.

  Layouts (module settings): grid (default), list, compact (a <select>).
  Optional grouping by category; a search box above 8 coins (not in compact).
  The search box is wired by views/assets/receivify-picker.js through the
  data-receivify-* attributes.

  The checkout's "Place order" button submits this form; the redirect
  controller re-checks `receivify_coin` against the coins you enabled.
*}
{if $receivify_custom_css}
  <style>{$receivify_custom_css nofilter}</style>
{/if}
<form action="{$receivify_action|escape:'htmlall':'UTF-8'}" method="post" id="receivify-payment-form">
  {if $receivify_count == 1}
    <input type="hidden" name="receivify_coin" value="{$receivify_cards[0].id|escape:'htmlall':'UTF-8'}">
  {elseif $receivify_count > 1}
    <fieldset class="{$receivify_classes|escape:'htmlall':'UTF-8'}" data-receivify-picker{if $receivify_accent} style="--receivify-accent: {$receivify_accent|escape:'htmlall':'UTF-8'};"{/if}>
      <legend class="receivify-coins__legend">{l s='Pay with' mod='receivifypayments'}</legend>
      {if $receivify_layout == 'compact'}
        <select class="receivify-coins__select" name="receivify_coin" aria-label="{l s='Coin and network' mod='receivifypayments'}">
          {foreach from=$receivify_groups item=group}
            {if $group.label}<optgroup label="{$group.label|escape:'htmlall':'UTF-8'}">{/if}
            {foreach from=$group.cards item=coin}
              <option value="{$coin.id|escape:'htmlall':'UTF-8'}"{if $coin.id == $receivify_selected} selected{/if}>{$coin.label|escape:'htmlall':'UTF-8'}</option>
            {/foreach}
            {if $group.label}</optgroup>{/if}
          {/foreach}
        </select>
      {else}
        {if $receivify_search}
          <input type="search" class="receivify-coins__search" data-receivify-coin-search placeholder="{l s='Search coins or networks' mod='receivifypayments'}" aria-label="{l s='Search coins or networks' mod='receivifypayments'}">
        {/if}
        {foreach from=$receivify_groups item=group}
          <div class="receivify-coins__group" data-receivify-group>
            {if $group.label}<p class="receivify-coins__group-title">{$group.label|escape:'htmlall':'UTF-8'}</p>{/if}
            <div class="receivify-coins__grid">
              {foreach from=$group.cards item=coin}
                <label class="receivify-coin" data-receivify-search="{$coin.search|escape:'htmlall':'UTF-8'}">
                  <input class="receivify-coin__input" type="radio" name="receivify_coin" value="{$coin.id|escape:'htmlall':'UTF-8'}"{if $coin.id == $receivify_selected} checked{/if}>
                  <span class="receivify-coin__icon" aria-hidden="true">
                    <img class="receivify-coin__logo" src="{$coin.logo|escape:'htmlall':'UTF-8'}" alt="" width="32" height="32" loading="lazy" decoding="async">
                    {if $coin.chain_logo}
                      <img class="receivify-coin__badge" src="{$coin.chain_logo|escape:'htmlall':'UTF-8'}" alt="" width="16" height="16" loading="lazy" decoding="async">
                    {/if}
                  </span>
                  <span class="receivify-coin__text">
                    <span class="receivify-coin__symbol">{$coin.symbol|escape:'htmlall':'UTF-8'}</span>
                    <span class="receivify-coin__network">{$coin.network|escape:'htmlall':'UTF-8'}</span>
                  </span>
                </label>
              {/foreach}
            </div>
          </div>
        {/foreach}
        {if $receivify_search}
          <p class="receivify-coins__empty" data-receivify-empty hidden>{l s='No coin matches your search.' mod='receivifypayments'}</p>
        {/if}
      {/if}
    </fieldset>
  {/if}
</form>
