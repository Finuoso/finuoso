{{-- Shows or hides the table of contents beside a help page — the help-shell
     component's panel. A checkbox styled as a toggle button rather than a
     button with a script of its own, because view-prefs.js already serves a
     checkbox: it flips show-contents on the layout and saves the answer, so the
     panel is still open on the next topic and in the next browser. The checked
     state is the server's, so nothing flashes on load.

     Hidden below lg, input and all: under that width there is no room for the
     panel beside the article, and the layout ignores the class there anyway.
     See the contents rule in docs/help-rules.md. --}}
<input type="checkbox" class="btn-check d-none d-lg-inline" id="helpContentsToggle" autocomplete="off"
       data-view-pref="help.show_contents"
       data-view-pref-target="#helpLayout"
       data-view-pref-class="show-contents"
       @checked(App\Support\ViewPreference::get('help.show_contents'))>
<label for="helpContentsToggle"
       class="btn btn-sm btn-outline-secondary help-contents-button d-none d-lg-inline-flex align-items-center gap-1"
       title="Show the table of contents">
    <x-icon-contents width="14" height="14" />
    Contents
</label>
