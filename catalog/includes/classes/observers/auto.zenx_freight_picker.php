<?php
/**
 * zenX Shipping freight delivery-location picker renderer.
 *
 * The shipping module returns the picker in the quote's html_input
 * key, but neither core's checkout/estimator templates nor
 * ZCA Bootstrap print that key, so on a stock store the dropdown
 * never reached the page. This observer ships the rendering with
 * the package: at NOTIFY_FOOTER_END (after the shipping quotes
 * have been computed and the methods rendered) it injects the
 * picker the module generated during quote(), unless the active
 * template already printed it (dedupe by data-zenx-freight-picker,
 * so templates that do print html_input never get a second copy).
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxFreightPicker extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_FOOTER_END']);
    }

    public function update(&$class, $eventID, $paramsArray = [])
    {
        global $current_page_base;
        $pages = [
            'checkout_shipping',
            'checkout_one',
            'zenx_checkout',
            'shopping_cart',
            'popup_shipping_estimator',
        ];
        if (!in_array((string)$current_page_base, $pages, true)) {
            return;
        }
        $picker = (string)($GLOBALS['zenx_freight_picker_html'] ?? '');
        if ($picker === '') {
            return;
        }
        echo self::injectionScript($picker);
    }

    /**
     * Script that inserts the picker HTML into the shipping-methods
     * area when the template did not already render it. Shared with
     * the popup-estimator template override, whose page has no
     * footer notifier.
     */
    public static function injectionScript(string $picker): string
    {
        $json = json_encode($picker, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<script>(function(){'
            . 'if(document.querySelector("[data-zenx-freight-picker]")){return;}'
            . 'var tmp=document.createElement("div");tmp.innerHTML=' . $json . ';'
            . 'var picker=tmp.querySelector("[data-zenx-freight-picker]");'
            . 'if(!picker){return;}'
            . 'var scripts=tmp.querySelectorAll("script");'
            . 'var anchor=document.querySelector(\'input[type="radio"][name="shipping"][value^="zenxshipping_"]\')'
            . '||document.querySelector(\'input[type="radio"][name="shipping"]\');'
            . 'var placed=false;'
            . 'if(anchor){'
            . 'var fs=anchor.closest("fieldset");'
            . 'if(fs){var legend=fs.querySelector("legend");'
            . 'if(legend){legend.after(picker);}else{fs.insertBefore(picker,fs.firstChild);}'
            . 'placed=true;}'
            . 'else{var row=anchor.closest("tr,li,div");'
            . 'if(row&&row.parentNode){row.parentNode.insertBefore(picker,row);placed=true;}}'
            . '}'
            . 'if(!placed){'
            . 'var est=document.querySelector("#shippingEstimatorContent,.shippingEstimatorWrapper,form[name=\\"estimator\\"]");'
            . 'if(est){est.appendChild(picker);placed=true;}'
            . '}'
            . 'if(!placed){return;}'
            // Scripts set via innerHTML never execute; re-add the
            // picker's show/hide sync script as a live element.
            . 'scripts.forEach(function(old){'
            . 'var s=document.createElement("script");s.textContent=old.textContent;'
            . 'document.body.appendChild(s);});'
            . '})();</script>';
    }
}
