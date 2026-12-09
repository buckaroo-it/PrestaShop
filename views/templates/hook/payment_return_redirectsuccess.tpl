{*
*
 *
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * @author Buckaroo.nl <plugins@buckaroo.nl>
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   http://opensource.org/licenses/afl-3.0 Academic Free License (AFL 3.0)
*}
<h1>{l s='Your order  is complete.' mod='buckaroo3'}</h1>
<br/>
{l s='You have chosen the' mod='buckaroo3'} {$order->payment|escape:'html':'UTF-8'} {l s='payment method.' mod='buckaroo3'}
<br/>
{foreach from=$transfer_details item=block}
    {if $block.type == 'table'}
        <table class="bankdetails">
            {foreach from=$block.rows item=row}
                <tr>
                    <td class="label">{$row.label|escape:'htmlall':'UTF-8'}</td>
                    <td class="labelvalue">{$row.value|escape:'htmlall':'UTF-8'}</td>
                </tr>
            {/foreach}
        </table>
    {else}
        <p>{$block.text|escape:'htmlall':'UTF-8'}</p>
    {/if}
{/foreach}
<br/>
{l s='Your order will be sent very soon.' mod='buckaroo3'}
<br/><br/>
{l s='For any questions or for further information, please contact our customer support.' mod='buckaroo3'}
<br/>

<br/>

{if $order}
    <p>{l s='Total of the transaction (taxes incl.) :' mod='buckaroo3'} <span class="bold">{$price|escape:'html':'UTF-8'}</span></p>
    <p>{l s='Your order reference ID is :' mod='buckaroo3'} <span class="bold">{$order->reference|escape:'html':'UTF-8'}</span></p>
{/if}