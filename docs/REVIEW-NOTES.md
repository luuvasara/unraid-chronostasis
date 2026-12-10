# Review notes

Questions from an automated whole-repository review (2026-12-10) that were checked against the code and need no change.

- Open at the drop warning (`action.php`): `cs_upgrade_open()` only returns a url or an error, never a `warn`. Only retry and put back ask for confirmation, and the page resends `confirmed=1` only after a `warn`, so Open cannot loop.
- A private image replaced because of an anonymous refusal: nothing in the plugin changes `Repository`; it only edits Config fields. A stored login makes the answer "unknown", not "unavailable". The guide text that says the template's image "replaces it" tells you what to change yourself.
