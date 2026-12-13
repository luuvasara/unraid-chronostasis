# Review notes

Questions from an automated whole-repository review (2026-12-10) that were checked against the code and need no change.

- Open at the drop warning (`action.php`): `cs_upgrade_open()` only returns a url or an error, never a `warn`. Only retry and put back ask for confirmation, and the page resends `confirmed=1` only after a `warn`, so Open cannot loop.
- A private image replaced because of an anonymous refusal: an upgrade edits the Config fields (each keeps your value and takes the template's name, description, default and flags; the ones you answered for change as you answered); `Repository` only when you answer "Use the template's image"; `TemplateURL` and `Icon`, to the address Community Applications lists now and its icon, unless you answer "Keep the old address"; and `ExtraParams` and `PostArgs` only for the options you answered for. An anonymous refusal alone never replaces the image. A stored login makes the answer "unknown", not "unavailable". The guide text that says the template's image "replaces it" names the change it offers: the image changes only when you answer "Use the template's image".
