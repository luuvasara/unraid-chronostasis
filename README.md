<img src="icon.png" width="96" alt="Chronostasis">

# Chronostasis for Unraid

Unraid keeps your own copy of a Docker template when you install an app: your old settings. Community Applications templates keep moving: new fields, renamed fields, new images, new addresses. Old settings stay as they were, and nothing tells you.

Chronostasis compares old settings with the template in Community Applications, asks about each difference, and opens the upgraded settings in Unraid's form. Nothing happens to a container until you press Apply there. It sends nothing.

A difference is not always a problem, and the template can be the older side.

## Screenshots

The check: how many differences to look at, and two ways through them.

![The check](docs/screenshots/check.png)

One difference, with its question.

![One difference](docs/screenshots/question.png)

Finish: upgrade, report, both or neither.

![Finish](docs/screenshots/finish.png)

Upgrade: old settings against upgraded settings, before Unraid's form opens.

![Upgrade](docs/screenshots/upgrade.png)

Report: the text to copy, with no values in it.

![Report](docs/screenshots/report.png)

## What it shows, per app

Counted as something to check:

- A required field with no default that old settings do not have
- A variable the template renamed: same name, new target
- A different image
- Community Applications moderator comments, deprecated and blacklisted apps. A note about Privileged or host network says whether your settings use it

Everything else stays collapsed under Other differences for each app:

- Other fields new in the template, and fields only in old settings
- Fields whose required flag or default differs. The card shows the old default next to the template's, and your value apart, which an upgrade keeps
- A saved template address that is gone or not the one Community Applications lists. Unraid keeps the address with the settings but runs nothing from it, so the app is not affected

A path, port or device that keeps its name and type in the template but sits at another target is not an update: the target is a location you may have chosen, and your setting keeps working as it is. Chronostasis leaves it alone and mentions it in one line, for reference, such as "Template now maps Media to /movies (yours: /Unite/Media); your setting is kept."

A variable is different. For a variable the target is the setting name the app reads, so when the template renames it, an updated app no longer sees your value under the old name. Chronostasis counts it as something to check and offers to move your value to the new name, or to keep the old variable as it is. Upgrade moves the value by default.

Also shown: ports that do not apply, because the app shares another container's network, and fields you turned off, which are not compared.

There are two ways through, each one difference at a time, with a diagnosis and links to the app's support, project, current template and template in use. Start with the ones to check. The other differences are for when you want old settings to match the template. Dismiss what you have checked; it returns if the template changes that item.

Each field shows old settings above and the template below, with your value carried over, and one question:

- A field only in old settings: is it your own, or do you want to report it and ask what it means?
- A new field in the template: do you want to include it?
- A new field that looks like one in old settings: are they a match? This is a guess, and you can pick another field to compare.

A template default with `|` in it, ex. `yes|no`, is a list: Unraid's form shows a Variable like that as a list of the choices and sets the first one when the value is not one of them. So the page shows the value that will be set, then the choices: "yes (a list: yes or no; Unraid picks the first)", and Include it writes yes. If your value is not one of the choices, the page says that the form would show the first one instead.

When the same author moved a template (the same image name, and the same GitHub account or support link), the page says so and names that evidence, whether the old address still answers or is gone. The differences are with the template at the current address, and an upgrade takes that address and its icon; "Use the current address" is an upgrade on its own. Where the GitHub account or the image differs, the page names the difference.

An image under the same name on two registries, ex. Docker Hub and ghcr.io, is named with both registries and a link to each page. Upgrade keeps your image unless you answer "Use the template's image".

Extra Parameters and Post Arguments are compared option by option and by value, so `--tmpfs /run` and `--tmpfs=/run` are the same option. When the template sets an option old settings do not have, ex. `--tmpfs=/run`, you answer "Add to Extra Parameters" or "Leave it out of mine": Add puts only the template's words at the end of yours and leaves your own words as written. When it sets one another way, ex. `--restart=always` in old settings against `--restart=unless-stopped` in the template, you answer "Use the template's" or "Keep mine"; your other options stay. Each difference quotes the template's own reason where its change log or description gives one. Extra Parameters that use the shell (`$( )`, a pipe, `;`, a `#` comment, more than one line) are not compared and get no answer, and the card says why. Values of secret-like options are never shown.

A different image or an Extra Parameters option changes only when you answer for it. The template address changes with any upgrade of the app, unless you answer "Keep the old address". All of these change only in the upgraded settings, which you review in Unraid's form before Apply. Where the template now comes from another GitHub account or names another image, the card says so in its first lines, before the answers.

## Finish: upgrade or report

Finish offers two separate next steps, each one app at a time. Your answers and the renames the template confirms are listed there, so you can see what goes where.

Your answers stay in this browser if you reload the page, and the walk continues where you left off. They hold names only, no values. Forget my answers clears them.

### Upgrade

You see old settings above and upgraded settings below, and what the form would change on its own. Review in Unraid's form saves old settings to the flash drive first, then opens the form filled in, so nothing has to be typed or copied. Check it and press Apply. Backups are kept until you delete them.

If Apply fails, Unraid will already have removed the container. That is how Unraid has implemented Apply. Come back to the page: the error is shown if it can be found, and you can try again with the upgraded settings or go back to the old settings. Both open Unraid's form. Your app's folders on the server are not touched.

If the container starts and then stops, the page shows its exit code in plain words, when it stopped, and Required fields that are empty now or differ from old settings. The last 40 lines of its log open on request: they are shown on the page only and never saved. A button opens Unraid's own log window, the same as Logs on the Docker tab. Once the container runs, after a retry or a start from the Docker tab, the page says so, with when it stopped and when it ran.

Unraid does not keep every error. To find it, Chronostasis can check the image again and create a temporary container with only the image and the extra parameters. That container never starts and is removed at once.

Unraid's form saves only the fields it knows. A memory limit (`<Memory>`) and extra networks (`<ExtraNetworks>`) have their own fields from Unraid 7.4 on; the form in 7.3 and 6.12 has neither. So if the settings to open hold one of them and the form on your server has no field for it, Chronostasis says so before the form opens: pressing Apply there would remove it. It says what to do instead: for a memory limit, add `--memory=<the limit>` to Extra Parameters in the form; extra networks can be connected again with `docker network connect` after Apply, until the container is next recreated. Chronostasis reads this from the form's own code, not from the version number.

Compose containers are left alone. An app that stays on its own version says so: the comparison is with the current template, which may describe a newer version.

Backups stay on the flash drive. If an app's container and saved settings are gone, its backups are listed on the page and open in Unraid's form.

Values are shown only on your own server; they are never in reports or in anything you copy or paste.

### Report

The report holds only what you added to it or asked about; nothing goes in by itself. Each app gets its own text to copy, with a link to its support thread: field names, app, image, template addresses, and the plugin and Unraid versions, plus any field mappings you added. Post it wherever you choose. Hostnames, IP addresses and share paths are left out.

## Plugins tab

Plugins can get in each other's way, or in Unraid's: one plugin brings python3 and another needs it, two plugins set the CPU governor, a plugin changes one of Unraid's own files, Community Applications marks a plugin deprecated. The Plugins tab looks for these when you press Check now.

![Plugins](docs/screenshots/plugins.png)

Each finding says what was found, why it matters, an example, what you can do on Unraid's own pages, how to undo it, and its sources with the date they were read. Findings come in four groups: Act now (can lose data or break the server), Check (something does not work as you expect), Good to know (works now, but a removal or an update can break it) and For reference.

What it looks at:

- Commands one plugin brings and others use (python3, perl, node), and which plugin provides them
- What Community Applications says about each installed plugin: deprecated, blacklisted, not for this Unraid version, a missing requirement, a moderator note. For a deprecated plugin with no successor named there, other maintainers' versions are listed with facts from the feed; none is recommended
- Known pairs of plugins that should not run together, from a knowledge base that ships with the plugin
- Unraid files that plugins change, and whether a file is changed now
- Two plugins that set the same system setting, driver settings in `/boot/config/modprobe.d`, two packages with the same file
- Jobs that start at the same minute (with [Timetable](https://github.com/luuvasara/unraid-timetable) installed, its own overlap warnings)
- Writes to the flash drive in the hour before the check, two plugins on one port, leftovers in `/boot/extra` and `plugins-error`, and how many plugins poll drives for SMART data
- Unraid's own files that a plugin's package replaces, and such a file missing after the package was removed: Unraid lists no owner for most of its files, so a removal deletes them until a reboot
- A package that two plugins bring, where removing one plugin takes it from the other; perl modules built for another perl than the server's; pip that installs for another python3 than the one that runs
- Owner and mode of `/`, `/usr` and other system folders: sshd refuses key logins when they are not root-only, and some plugin packages change them when installed

When Fix Common Problems runs the same check, the Plugins tab gives it one line that points to Fix Common Problems' results instead of a second finding; without it, or with a version that lacks the check, the finding is shown here and says so. A finding about a known plugin names the plugin version it was seen in; a newer installed version still gets the finding, marked as not yet checked.

The check is read-only: it reads plugin files, package records, settings under `/boot/config`, `/proc` and `/sys`. It opens nothing under `/mnt` or `/dev` and runs no program, so no disk spins up. Nothing is changed for you; each step names the page or file where you make the change. The report stays in RAM.

The knowledge base is part of each release and is never downloaded. Every entry cites public sources and has a date by which they are read again; an entry past that date is marked on the page.

Copy report gives a text to paste in a support thread: the names and versions of plugins listed in Community Applications, the Unraid and Chronostasis versions, and the finding ids. No paths, settings or names of private plugins.

## Install

Requires Unraid 6.12 or later. In **Plugins, Install Plugin**, paste:

    https://raw.githubusercontent.com/luuvasara/unraid-chronostasis/main/unraid-chronostasis.plg

Nothing is checked at install or at boot. Open **Settings, Chronostasis** and press **Check now**, on the Check tab for templates and on the Plugins tab for plugins.

## What a check does

It reads the saved templates in `/boot/config/plugins/dockerMan/templates-user`, gets the Community Applications feed (or uses the copy Fix Common Problems downloaded in the last day), and asks each saved template address for its status. A template sets its own address, so only public addresses are asked: one that points to this server or your own network, directly or through a redirect, is shown as not asked, and these requests go without a proxy from the environment. The report stays in RAM. On the flash drive it writes only in its own folder: the dismiss list; when you upgrade an app, the backups of old settings and the job list `upgrades.json`, which records each upgrade you opened (its backup and where it stands) so the page can follow Apply in the other tab and offer Try again or Go back. The upgraded settings stay in RAM until Apply has worked.

## License

GPL-2.0, see [LICENSE](LICENSE).
