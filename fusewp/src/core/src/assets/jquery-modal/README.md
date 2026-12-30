# jQuery Modal (bundled, patched)

Version 0.9.1-self-fix: jQuery Modal 0.9.1 (https://github.com/kylefox/jquery-modal) with two calls changed so
jQuery Migrate has nothing to flag. No released version fixes them (0.9.2 still has both).

In `jquery.modal.min.js`, `open()`:

- `this.anchor.blur()` became `this.anchor.trigger("blur")`
- `this.$blocker.click(function…)` became `this.$blocker.on("click", function…)`

Used for the integrations' Configure dialogs (`rel="modal:open"`, Settings). If you replace the file, make the
same two changes, keep "-self-fix" in the header, and check a Configure dialog opens and closes (button, Escape,
a click on the dark overlay) with `SCRIPT_DEBUG` on and no `JQMIGRATE` warning in the console.
