# S3 design review: CRM SaaS pricing form

- Date: 2026-10-31. Reviewer: crm-ux-designer. Type: post-build review. The reviewer did not edit any app code.
- Screen: `/crm/products/{product}/saas-pricing` (`crm.products.saas-pricing`). Also covers the "SaaS calculators" block on `/crm/products`.
- Reference: `.claude/web/shop.html` screen 14 (`#/admin-saas`), the S3 decisions in `.claude/roadmap.md`, and the CLAUDE.md Design System & Mockups section.
- Method: code review of `app/Livewire/Crm/Products/SaasPricing.php`, `resources/views/livewire/crm/products/saas-pricing.blade.php`, `.../partials/saas-field.blade.php`, `lang/{uz,ru,en}/saas.php`, `resources/views/livewire/crm/section-index.blade.php`, `App\Services\Pricing\{SaasPricing,SaasPricingValidator}`. A live render was not possible because browser and `.env` access were denied in this session. The layout notes come from the Tailwind classes and computed widths (360px gives 328px of content, 296px in a card and about 270px inside a resource fieldset). qa-tester should confirm them in a browser.

## Verdict

The structure is sound and consistent with the Categories form. It reuses the same input, card and button tokens, has an error summary with linked inline errors, uses `x-crm.unsaved-guard` and `x-crm.confirm-modal`, gives 44px targets and 16px inputs on phones, adds `lang` on the language inputs, and is admin-only throughout.

Two flow bugs will hide presets from the shop without any visible cause. One rendering gap means a new "choice" resource can't get its default option until a save fails. These three are must-fix. The rest is about making a very long form scannable, keeping keyboard focus after add, remove and move, and tightening the copy.

## Must-fix

M1. **Adding a resource or changing a resource's type makes every preset stale.** `SaasPricing::presetFits()` needs a value for every resource. `addResource()` (SaasPricing.php:99) does not add the new resource to the existing presets, and `updatedResources()` (:76) keeps the old preset value when the type changes (for example "4" left on a resource that is now a select). On the next save every preset is hidden in the shop, and the admin has to re-enter values in N presets.
   - Change: in `addResource()`, set `$this->presets[*]['values'][$uid]` to the new resource's default.
   - In `updatedResources()`, when the type changes, reset each preset's value for that uid to the new default.
   - When a range's min, max or step changes, do NOT rewrite preset values. That case is the intended "flag, don't silently change" rule.

M2. **The "Not set" option in preset value pickers creates a hidden preset.** saas-pricing.blade.php:258 and :264 offer "Not set", but a preset with a missing value is stale (`presetFits()` checks `count($values) !== count($this->resources)`), so the preset disappears from the shop.
   - Change: remove the empty option from the toggle and select pickers in the presets section.
   - For range inputs, show the allowed values as a hint under the input (see S6) instead of allowing blank.
   - If a blank value is ever wanted, it needs a business rule ("blank = default") from pm first.

M3. **Dependent UI is stale until a server round trip.** All text fields use deferred `wire:model` (partials/saas-field.blade.php:312). As a result:
   - The "Default option" select (blade:149-157) does not list option codes typed since the last request. A new choice resource cannot get a default without first failing a save.
   - Resource headers, the `aria-label`s on move and remove ("New resource: move up") and the preset value labels show "New resource" until the next request.
   - Change: use `wire:model.live.blur` (CLAUDE.md: `.blur` alone sends nothing in Livewire 4) for `resources.*.key`, `resources.*.label.uz`, `resources.*.options.*.code` and `resources.*.options.*.label.uz`. Add a `$path`-based `live` flag to the partial so only these fields change.

M4. **The result of Save is off-screen.** Save sits in the sticky bar at the bottom of a page that is several thousand px long on phones. The "Saved. Shop "from" price …" banner (blade:51-53) and the stale-presets warning (blade:55-65) render at the top, so sighted users see nothing happen. Only the sr-only status announces it.
   - Change: put a short status next to Save in the sticky bar ("Saved · from 245 000 soʻm / oy", or "Saved · 2 presets hidden in the shop" linking to `#sp-presets-title`). Keep the top banners.
   - Pattern: the mockup's `.ap-status` inside `.ap-cmdbar`.

## Should-fix

S1. **Stale presets are only known right after a save.** `mount()` does not compute them. After a reload the admin has no sign that a preset is hidden in the shop, and the preset card itself never shows it.
   - Change: compute `stalePresets` in `mount()` when rates exist, and keep them by key (not by display name).
   - Change: give each stale preset fieldset (blade:236) a warn badge, "Hidden in the shop" (`x-crm.badge tone="warn"`).
   - Change: mark each offending value with a warn line, e.g. "Not in 1–32 (step 1)" or "No such option". Use warn styling, not `aria-invalid`.

S2. **The long repeating form is hard to scan.** A range resource is 14 stacked fields on phones (about 1,100px each), and VPS has 5+ resources.
   - Change: make each resource card collapsible with a one-line summary, e.g. "2 · Operativ xotira · Diapazon · 1–64 GB · 45 000 soʻm/GB". Use a button with `aria-expanded` and `aria-controls`, not `<details>`, so open state survives morphs.
   - Change: collapse saved, valid resources on load. Open new resources, resources with errors, and the resource the error summary links to.
   - Change: show the type as an `info` badge in the header, as in the mockup (`.ap-res-head` badge).
   - Change: show a count badge in the section headers ("Resources 5", "Periods 3"), as in the mockup.
   - Change: on phones, put Min / Max / Step / Default 2 per row (`grid-cols-2`). At about 130px each they fit.
   - Change: move the three "Note (…, optional)" inputs behind a "Note for the customer (optional)" toggle that is open when any note is filled.

S3. **Focus is lost after structural actions.** Remove resource, option, period or preset removes the focused button. Move up on the 2nd item (or down on the second-last) disables the button that has focus. Add puts the new block far above the Add button. In all these cases keyboard and screen-reader users land on `<body>`.
   - Change, after **add**: focus the new block's first field (resource → Key, option → Code, period → Months, preset → name UZ).
   - Change, after **remove**: focus the next block's header or first control, else the section's Add button.
   - Change, after **move**: keep focus on the moved resource's move button in the new position. If that button is now disabled, focus the other move button. Announce "Moved to position N" in the existing `role=status` region.
   - Implementation: dispatch a browser event with the target id from each action and focus it in `$nextTick`.

S4. **Icon-only buttons have no visible label or tooltip** (CLAUDE.md rule). Move up, Move down and Remove resource (blade:102-107) and Remove period (:219-220) have only `aria-label`.
   - Change: show the text at `sm` and up, as in the mockup ("Yuqoriga / Pastga / Oʻchirish" with `ap-hide-sm`), and add `title` on phones.
   - Also make removal look the same everywhere: options and presets use the outlined danger button with text, resources and periods use a grey icon button with a red icon. Pick the outlined danger style for all four.

S5. **Removing a filled resource has no confirmation.** It also silently drops that resource's values from every preset. The only "undo" is leaving the page and losing all edits.
   - Change: if the resource has a key or uz name, ask through `x-crm.confirm-modal` (tone danger). Body: "Remove the resource «:name»? Its values are removed from :count presets. Nothing is saved until you press Save."
   - Blank resources are removed at once. Options and periods don't need a confirmation.

S6. **Preset range inputs give no guidance** (blade:255).
   - Change: add a hint linked by `aria-describedby`, e.g. "1–64, step 1" / "1–64, qadam 1" / "1–64, шаг 1". Add a new key `saas.form.allowed_range`.

S7. **The error summary does not refocus on a second failed save.** `x-init="$el.focus()"` (blade:73) runs only when the box first appears. A second failed save with the box still there neither moves focus nor reliably re-announces.
   - Change: follow `offers/create.blade.php:45`, using `wire:key` plus `$nextTick(() => $el.focus())`, and include a save-attempt counter in the key so it re-inits on every failed save.
   - Change: add `scroll-margin-top` (topbar height plus 8px) to the form fields, because the sticky topbar (`layouts/crm.blade.php:108`) covers the label when a summary link jumps to a field.

S8. **Some errors have no inline target.**
   - The `presets` error (`presets_max`, `presets_invalid`) has no element with `id="sp-presets"`, so its summary link goes nowhere. Change: add `@error('presets')` in the presets card head, as for resources and periods (blade:89, :211).
   - Better still: disable "Add …" when a list is at its maximum (30 resources, 20 options, 12 periods, 20 presets) and show a hint, "At most 20".

S9. **Validation messages identify items by number only.** "Resource 3, option 2: the code …" is hard to map on a long page. The mockup used "2-resurs (Protsessor)".
   - Change: pass the uz name, falling back to the key, into `:item`.
   - en: "Resource 3 (RAM)"; ru: "Ресурс 3 (RAM)"; uz: "3-resurs (RAM)".
   - Files: `SaasPricingValidator.php:66-67` (resource_item), :282 (option_item), plus the three `lang/*/saas.php` `validation.resource_item` strings.

S10. **There is no live result at all.** Screen 14's main aid was the live preview (a sticky 400px aside from 1100px up), so the admin saw the shop price before saving. The build only shows the "from" price after a successful save.
   - Lighter option: a small "Result" card at the end of the form, or a line in the sticky bar, recomputed on each change while the form is valid. It would show the "from" price and one line per period ("12 oy (−15%): 208 250 soʻm/oy, jami 2 499 000"). Use `SaasCalculator` server-side, and show "Fix the errors to see the price" when invalid.
   - **pm decision:** build the light version now, or park the full shop preview.

S11. **The 1-month period can be removed.** It is required (`one_month_required`), but its Remove button is active (blade:219).
   - Change: disable Remove on the row whose months value is 1 when no other 1-month row exists, and add the hint "Required" (`periods_hint` already says so).

S12. **Copy fixes.**
    - **uz** `form.key` "Kalit" clashes with the toggle type "Ha / yoʻq (kalit)", where kalit means switch. Change `key` to "Texnik nom (key)" and `types.toggle` to "Ha / yoʻq (oʻchirgich)".
    - **Add buttons in all three languages** are awkward ("Add a yes / no", "Ha / yoʻq qoʻshish", "Добавить да / нет"). Change to:
      - en "+ Slider", "+ On/off switch", "+ List of options"
      - ru "+ Ползунок", "+ Переключатель", "+ Список вариантов"
      - uz "+ Surgich", "+ Oʻchirgich", "+ Variantlar roʻyxati"
      - Put them after a visible label "Add a resource:" / "Resurs qoʻshish:" / "Добавить ресурс:".
    - **uz** «dan» narxi (`intro`, `saved`) reads badly. Use "Doʻkondagi boshlangʻich narx (… soʻmdan / oy)". Example: `saved` → "Saqlandi. Doʻkonda: :price soʻmdan / oy."
    - **uz** `months` "Oy" → "Muddat, oy". **ru** `months` "Месяцев" → "Срок, мес." This matches the mockup and reads as a field label.
    - **en** `status_off` "No calculator" → "Calculator off" (parallel with "Calculator on"). ru and uz are already parallel enough.
    - **uz** `preset_item` ":n-tayyor toʻplam" vs `form.preset_n` ":n-toʻplam". Use one term.
    - **ru** `fallback_hint` "Если пусто, название UZ." → "Если пусто, показывается название UZ."

## Nice-to-have

N1. Unit select (blade:127) prints "GB (GB)" and "pcs (pcs)" in en. Print the code in brackets only when it differs from the label.

N2. Show numbers with thousands separators on load (`fillFrom()` → "1 200 000"). `number()` already accepts spaces. Prices like 1200000 are easy to misread by a zero.

N3. Page title: `->title(__('saas.form.title'))` is the same for every product, so browser tabs can't be told apart. Use ":product — SaaS price calculator".

N4. Breadcrumb: add `aria-current="page"` to the last item (blade:32). Replace the empty spacer `<div class="mt-4"></div>` (blade:48) with a margin on the elements.

N5. Drop `pb-24` on the form (blade:83). The sticky bar is the form's last child, so the padding only adds 96px of blank space below it at the end of the page. The Categories form has none.

N6. Make the sticky bar match the Categories form (`categories/form.blade.php:242`: `bg-canvas/95 backdrop-blur`, no card border), or move both to one shared look. Right now two CRM forms have two different command bars.

N7. Turn-off confirm (blade:291): add `busy: @js(__('saas.form.turning_off'))` like the other confirms. After `turnOff()` the trigger button disappears, so send focus to the h1 or the off notice.

N8. Add a product switcher (a select of SaaS products) in the header, as in the mockup. Admins tune the 3 products together.

N9. "SaaS calculators" block (`section-index.blade.php:24-35`):
   - add a trailing chevron so rows read as links;
   - show the current "from" price (`saas_from_price`) per row.

N10. Explain the asterisk once at the top of the form: "* required" / "* majburiy" / "* обязательно".

N11. Explain why the key must not change: "used in saved quotes". Otherwise drop the warning, since the form already keeps presets intact through uids.

N12. Option rows at 768px (`sm:grid-cols-[repeat(5,…)_auto]`, about 114px per field) wrap longer ru labels ("Доплата: сум / мес.") onto 2 lines. Use `sm:grid-cols-2 lg:grid-cols-[repeat(5,…)_auto]`, or move the price next to the code on the first row.

## Questions for pm (business rules, not decided here)

- Q1. Does a "choice" resource need at least 2 options? The mockup required 2; the build allows 1.
- Q2. What is the maximum period discount? The mockup said 0–90% with a warning above 30%; the build allows 0–99% with no warning.
- Q3. S10: build the light live result now, or park the full shop preview?

## Breakpoints (from code; to be confirmed in a browser)

- **360px:** single column, no sideways scroll expected. Header tools are 3×44px plus the number badge, and long names wrap above them. The sticky bar fits Save plus "Kalkulyatorni oʻchirish" (about 300px of 328px). Period rows `1fr 1fr 44px` give about 100px per input, which is enough. The page is very long (S2).
- **768px:** two-column main grid. The names and notes grids are 3 columns at about 214px, and "Пояснение (UZ, необязательно)" wraps to 2 lines, which misaligns inputs in that row. Use `items-end` on that grid, or shorten the label to "Пояснение (UZ)" with "optional" in the group heading. Option rows: N12.
- **1280px:** the form is capped at 860px and the right ~120–300px is empty. That is where the mockup's preview lived (S10).
