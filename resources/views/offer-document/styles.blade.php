{{--
    Styles of the customer-facing offer document (x .ofd). dompdf-safe on purpose: tables, blocks and inline only,
    no flex/grid, no CSS variables; the template accent is written inline as a hex value.
--}}
<style>
    .ofd { font-family: 'DejaVu Sans', Arial, Helvetica, sans-serif; font-size: 10.5px; line-height: 1.45; color: #111827; position: relative; }
    .ofd table { width: 100%; border-collapse: collapse; }
    .ofd td, .ofd th { vertical-align: top; padding: 0; }
    .ofd .d-co { text-align: right; font-size: 10px; color: #374151; }
    .ofd .d-logo { max-height: 46px; max-width: 200px; }
    .ofd .d-brand { font-size: 15px; font-weight: bold; }
    .ofd .d-rule { border-top: 3px solid #1E3A8A; margin: 10px 0 14px; height: 0; }
    .ofd .d-h1 { font-size: 19px; font-weight: bold; line-height: 1.2; }
    .ofd .d-sub { margin-top: 3px; color: #374151; }
    .ofd .d-valid { display: inline-block; border: 1.5px solid #1E3A8A; border-radius: 6px; padding: 5px 9px; text-align: center; font-size: 10px; }
    .ofd .d-party td { padding: 8px 10px; border: 1px solid #e5e7eb; background: #f9fafb; width: 50%; }
    .ofd .d-lbl { font-size: 8.5px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; font-weight: bold; margin-bottom: 3px; }
    .ofd .d-text { margin: 14px 0 12px; white-space: pre-line; }
    .ofd .d-lines th { color: #ffffff; font-weight: bold; font-size: 9px; padding: 6px 6px; text-align: left; }
    .ofd .d-lines td { padding: 6px 6px; border-bottom: 1px solid #e5e7eb; }
    .ofd .d-lines tr { page-break-inside: avoid; }
    .ofd .d-lines tr.z td { background: #f9fafb; }
    .ofd .num { text-align: right !important; white-space: nowrap; }
    /* Headers may wrap (the numbers below never do), so a long "Amount incl. VAT" header never pushes the table off A4. */
    .ofd .d-lines th.num { white-space: normal; }
    /* Wide tables (excl. VAT columns, 9+ columns): smaller type and padding. */
    .ofd .d-lines.d-wide th { font-size: 7.5px; padding: 5px 3px; }
    .ofd .d-lines.d-wide td { font-size: 8.5px; padding: 5px 3px; }
    .ofd .d-tot td { padding: 4px 6px; }
    .ofd .d-tot .grand td { font-size: 13px; font-weight: bold; border-top: 2px solid #1E3A8A; border-bottom: 2px solid #1E3A8A; padding: 6px; }
    .ofd .d-keep { page-break-inside: avoid; }
    .ofd .d-terms td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; white-space: pre-line; }
    .ofd .d-terms td.k { width: 30%; font-weight: bold; white-space: normal; }
    .ofd .d-sign td { vertical-align: bottom; }
    .ofd .d-sign img.sig { max-height: 44px; max-width: 150px; }
    .ofd .d-sign img.stamp { max-height: 96px; max-width: 96px; }
    .ofd .d-foot { margin-top: 26px; border-top: 1px solid #e5e7eb; padding-top: 6px; color: #6b7280; font-size: 9px; }
    .ofd .d-watermark { position: absolute; top: 300px; left: 0; width: 100%; text-align: center; font-size: 72px; font-weight: bold; color: #dc2626; opacity: .12; transform: rotate(-30deg); letter-spacing: .08em; }
    .ofd .d-missing { color: #b91c1c; border: 1px dashed #dc2626; padding: 2px 4px; }
</style>
