# Express payment method configuration standard

**Status: proposed under BTI-1557, awaiting sign-off from Rene and Sander.**
Reference implementation: PayPal Express. Apple Pay and Google Pay were brought in line in BTI-1557;
section 4 records what changed per method.
The WooCommerce plugin should be checked against this document, so it describes settings by
*what they do* and *what the merchant sees*, not by Magento internals.

## 1. What the standard covers

The standard fixes what a merchant sees: **which settings exist, their labels, help text and
order**. It does not rename configuration keys. Each method keeps its existing config paths and
admin field ids, so stored values, `config.php`/`env.php` pins and deployment scripts keep working
and no data migration is needed.

## 2. Structure

Every express method (Apple Pay, Google Pay, PayPal Express) has:

1. The common method fields: Enable `<Method>`, Title, Display Subtext, Subtext Content/Style/Color,
   Sort Order. Same labels and help text on all three.
2. One **Method Specific Configuration** group, shown directly after the common fields and before
   *Advanced Configuration*. (Chosen over "Express Configuration": it is translated in 10 locales
   and also holds the inline/redirect checkout type.)
3. The existing Advanced Configuration group. Its own fields are not part of this standard;
   the **Method Visibility** sub-group nested inside it is, see the end of section 3.

## 3. Settings, labels and order

Settings inside *Method Specific Configuration*, in this order. `<Method>` is the method's display
name. "n/a" = not supported by the method, see section 5. Keys are relative to
`payment/buckaroo_magento2_<method>/`.

| # | Setting | Label | Apple Pay key | Google Pay key | PayPal Express key |
|---|---------|-------|---------------|----------------|--------------------|
| 1 | Inline or redirect checkout | `<Method>` Checkout Type | `integration_mode` | `integration_mode` | n/a |
| 2 | Buckaroo merchant GUID (Plaza: My Buckaroo > General > Guid) | (Merchant) Guid | `merchant_guid` | n/a | n/a |
| 3 | Buckaroo gateway merchant ID (Plaza: Services > Google Pay) | Gateway Merchant ID | n/a | `merchant_guid` | n/a |
| 4 | Provider merchant ID | `<Provider>` Merchant ID | n/a | `google_merchant_id` | `express_merchant_id` |
| 5 | Provider sandbox merchant ID | `<Provider>` Sandbox Merchant ID | n/a | n/a | `express_sandbox_merchant_id` |
| 6 | Pages showing the button | Enable or Disable `<Method>` Buttons | `available_buttons` | `available_buttons` | `available_buttons` |
| 7 | Button style | Button Style | `button_style` | `button_style` | `express_button_color` |
| 8 | Button shape | Button Shape | n/a | n/a | `express_button_rounded` |
| 9 | Button preview | Button Style Preview | `button_style_preview` | `button_style_preview` | `express_button_preview` |
| 10 | Skip billing info in the wallet popup | Do Not Ask for Billing Info in Checkout | `dont_ask_billing_info_in_checkout` | `dont_ask_billing_info_in_checkout` | n/a |

Rows 2 and 3 are different Buckaroo values, so they keep separate labels even though both are
stored under `merchant_guid`.

Shared help text: buttons "Select which buttons you want to be active.", style "What type of
button you want to show."

### Rules

- A setting a method does not support is **omitted and listed in section 5**. It never gets a
  different label or position on another method.
- Labels and help text are identical across methods except for the method or provider name.
- Settings that only apply to inline checkout depend on `integration_mode = 0` (everything after
  Checkout Type on Apple Pay and Google Pay).
- New express options are added to this table first, then to all three methods.
- Config keys are not renamed to match. Renaming a key would require a data patch covering all
  scopes plus `config.php`/`env.php` and a fallback for one release; only do so if a concrete
  need outweighs that.

### Method Visibility

Nested inside Advanced Configuration, but standardised: merchants compare it across methods the
same way as the rest. Same fields, same labels, same order on all three.

| # | Label | Key |
|---|-------|-----|
| 1 | Allow Customer Groups | `specificcustomergroup` |
| 2 | Allowed Currencies | `allowed_currencies` |
| 3 | Allowed Countries | `allowspecific` |
| 4 | Payment from Specific Country | `specificcountry` |

"Allowed Countries" is the label the other 37 method files already use, so the express methods
follow the rest of the plugin rather than the other way round.

PayPal Express also shows Min Order Amount and Max Order Amount above these. Giving Apple Pay and
Google Pay those fields is new functionality rather than a rename, so it is out of scope here and
is recorded as a deviation in section 5.

## 4. Status per method (BTI-1557)

| Method | Changes |
|--------|---------|
| PayPal Express (reference) | Group label; merchant ID / sandbox ID / buttons labels; Button Style help text. |
| Apple Pay | Group label capitalisation only; already matched. |
| Google Pay | Reordered (Checkout Type and IDs first); "Frontend Label"/"Frontend Sort Order" → Title/Sort Order; Enable/Title help text aligned; inline-only fields now depend on Checkout Type, like Apple Pay. |

**Follow-up after the QA review:** Google Pay's Method Visibility fields were reordered and its
country setting relabelled "Allowed Countries", matching Apple Pay and PayPal Express. "Enable
Paypal" and the Seller Protection warning were corrected to PayPal. Labels and order only, so no
config path changed and no data patch was needed; the nine locale files carrying those strings
were updated with them.

## 5. Deviations

| Method | Missing | Reason |
|--------|---------|--------|
| PayPal Express | Checkout Type, Buckaroo GUID / gateway ID, Do Not Ask for Billing Info | PayPal SDK has no hosted/inline choice and no billing popup; PayPal identifies the merchant by its PayPal merchant ID |
| Apple Pay | Gateway merchant ID, provider merchant ID, sandbox merchant ID, Button Shape | Not used by the Apple Pay integration |
| Google Pay | Buckaroo GUID, sandbox merchant ID, Button Shape | Not used by Google Pay |

Min Order Amount and Max Order Amount exist only on PayPal Express. Unlike the rows above this is
not an SDK limitation but an option that landed on one method and not the others, which is the
gap this standard is meant to make visible. Adding them to Apple Pay and Google Pay is new
functionality, so it needs its own ticket rather than this one.

## 6. Behaviour notes

- PayPal Express uses the Sandbox Merchant ID when the **PayPal method** is set to Test mode, not
  when the Buckaroo account is in test mode.

## 7. Open points

None. The one that stood here — whether to keep the "Enable Paypal" spelling because it was
translated in nine locales and "Enable PayPal" in none — was settled by renaming it and updating
those nine files in the same change.
