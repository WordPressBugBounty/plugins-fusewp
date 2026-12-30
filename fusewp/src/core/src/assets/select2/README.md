# Select2 (bundled)

Version 4.2.0, from the `select2` npm package (`dist/js/select2.min.js`, `dist/css/select2.min.css`), unchanged.
Loaded on FuseWP's admin screens by `RegisterScripts::admin_js()` / `admin_css()`.

Why 4.1: 4.0.13 called `jQuery.trim()` and `jQuery.isArray()`, which jQuery Migrate flags on every WordPress site.

4.2.0 has the same stylesheet as 4.1.1 and only bug fixes for FuseWP's uses (disabled options, Backspace with a clear
button, page scroll on close, stale AJAX results).

What changed for FuseWP's CSS in 4.1:

- A multiselect's search box is a `<textarea>` after the list of chips, not an `<input>` inside it. Rules that size
  every textarea must leave `.select2-search__field` alone (see `CustomSettingsPageApi::remove_white_styling_css()`).
- A chip's remove "×" is a `<button>`, absolutely positioned on the left.
- In the open list, a selected option has the class `select2-results__option--selected`; `aria-selected="true"`
  now marks the highlighted one.

To update: copy the two files from the new release and check the screens with a select2 (sync rule editor, Settings ›
General, the opt-in setup popup) at desktop width and 320px.
