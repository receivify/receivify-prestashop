{*
  Receivify for PrestaShop — the note shown under the payment option.
*}
<p>
  {l s='You will be taken to Receivify to pay. The price is locked in %currency% at the moment the invoice is created.' sprintf=['%currency%' => $currency.iso_code|default:''] mod='receivifypayments'}
</p>
<p>
  {l s='Your order is confirmed once the payment is seen and confirmed on-chain. Nothing is shipped before then.' mod='receivifypayments'}
</p>
