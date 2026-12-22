# Changelog

Copied by the build from the <CHANGES> block of unraid-chronostasis.plg; edit the .plg, not this file.

## 2026.12.23a
- The Plugins page and the Settings page show the plugin's own icon, the same picture as in Community Applications. They showed a general symbol, because the package did not include the picture.

## 2026.12.18a
- Author shown as luuvasara.

## 2026.12.13b
- Fix: "I did not press Apply" that could not be recorded (for example the flash drive is full) showed nothing, and the card stayed as it was. The page now says so, as Open does: "The answer could not be recorded, so nothing was changed." 2026.12.11a said Cancel did this, but the message was missing.
- The note on Docker Hub's pull limit quotes Docker's pulls page: 100 pulls in 6 hours per IPv4 address or IPv6 /64 subnet without an account.

## 2026.12.13a
- Extra Parameters: an option the template sets and old settings do not, ex. --tmpfs=/run, now has the answer "Add to Extra Parameters". It puts only the template's words at the end of yours; your own words stay exactly as written, quotes included. The Upgrade page shows Extra Parameters before and after, and nothing changes until you press Apply in Unraid's form, which recreates the container. "Leave it out of mine" stops asking. An option you set another way keeps "Use the template's" or "Keep mine".
- Fix: the same option written another way, ex. --tmpfs /run in old settings and --tmpfs=/run in the template, or -e TZ=UTC and --env=TZ=UTC, was shown as set otherwise. Options are now compared by their value, not their words, and mount options of your own on the same path count as set, ex. --tmpfs=/run:noexec,size=16m for a template's --tmpfs=/run (also -v and --device).
- Each Extra Parameters difference gives the template's own reason where it has one, read from the change log in the template file (or else its description), and a short note from Docker's documentation for --tmpfs, --restart, --init and --shm-size, with a link. Where the template history cannot tell whether the template added an option after you installed the app or you took it out, the card says so.
- Extra Parameters that use the shell (ex. $( ), a pipe, a ; or a # comment), run over more than one line, or end in a backslash are not compared option by option and get no answer. The card says why and names the template's words; yours are not shown.
- Post Arguments are compared the same way, as long as they start with the same command as the template's; when the command differs the card says so and offers no change. Nor is a change offered after a -- that ends the options, or to add or replace an option whose value is written as a separate word (in server --verbose run the run may be the next command); written as --verbose=run it is offered.
- Values of secret-like options (ex. -e API_KEY=..., -l TOKEN=..., --password, --token) are never shown on the page, in the upgrade rows or in the copied report: they read (hidden). Your Extra Parameters stay in the report only as a count of options the template does not set.
- Fix (present since the first release, 2026.11.06g): the check of template addresses followed an address, or a redirect, to any server, including this server and others in your network. A template sets its own address, so Chronostasis now asks only public addresses: it resolves the host, refuses this server (its public addresses too), private, link-local, carrier-grade NAT, multicast and reserved addresses, connects to the address it checked, without a proxy from the environment (a proxy would look the name up itself), and checks every redirect again (at most 3, with 10 seconds for an address and its redirects together); registry requests also go without such a proxy. A saved template whose address is local is shown as such, "not asked"; reading a template's change log follows the same rule.

## 2026.12.12a
- Fix: a template default written as a list, ex. yes|no, was shown as "yes|no". Unraid's form shows such a Variable as a list and sets the first choice when the value is not one of them, so the page now shows the value that will be set and the choices: "yes (a list: yes or no; Unraid picks the first)", with one line on why. For Default differs it says when your value is not one of the choices, as then the form shows the first one and Apply saves it. Masked fields still show nothing.
- Fix: Include it on a Label or Path whose default holds a "|" (ex. Host(`a`) || Host(`b`)) wrote only the part before it. Only a Variable is a list in Unraid's form; other types now take the whole default.
- The Upgrade page names the first choice for a value that is off its list, ex. "CACHE_MODE (full)".
- Template address: the card shows the address in your settings as text and the one Community Applications lists now as a link, and says that Unraid keeps the address with the settings but runs nothing from it, so the app is not affected. It is now one of the other differences, no longer one to check.
- A template the same author moved (same image name, and the same GitHub account or support link) is said to be a move, with that evidence, whether the old address still answers or is gone (404). Where the GitHub account or the image differ, the card names the difference.
- Upgrade for a template address: an upgrade takes the current address and its icon (before, the upgraded settings kept the old address, and Unraid's form keeps that field hidden). "Use the current address" is an upgrade on its own; "Keep the old address" leaves it. The reinstall advice is gone: Upgrade already saves a backup and opens Unraid's form, and Apply there recreates the container.
- Image differs: both images are named with their registry (Docker Hub, ghcr.io) and a link to its page. The same image name on two registries is said plainly, without "check that this is the same app". Upgrade keeps your image unless you answer "Use the template's image"; for Docker Hub the card gives one sourced reason to change (100 pulls in 6 hours per IPv4 address or IPv6 /64 subnet without an account, as Docker's pulls page says).
- Extra Parameters are compared option by option, ex. --restart=always against the template's --restart=unless-stopped. Each option the template sets otherwise is one of the other differences, with "Use the template's" or "Keep mine"; your other options stay, and nothing changes unless you answer. Your own words are read for the page only and are not in the report.
- The template name in the app's details links to the template, with its description in a tooltip.
- Copied report: the template address line names both addresses, ex. "in use <old> (answers 404), current <new> (Community Applications lists it; the file moved)", with the same-author evidence where there is some. Before, a gone address said only "the one in use answers 404". A 410 is named as 410.
- A container that stops after Apply: the card shows its exit code in plain words (ex. "exit 1: the app reported an error", "exit 137: it was killed, most often because it ran out of memory"), when it stopped, Docker's error, the last 40 lines of its log on request (shown on the page only, never saved) and a button to Unraid's own log window. Required fields that are empty now, or not what old settings had, are named. "Go back to the old settings" comes first.
- Fix: after "Try again", a container that then ran left the card at "stopped". The page stopped asking after one failed request, and a start of the same container (from the Docker tab, or by its restart policy) while the form stood open was never noticed. Both now move the card to done, with a line such as "Stopped once at 14:02 (exit 1), running after a retry at 14:06". When Docker or the server cannot be asked, the card says so and asks again.
- Community Applications notes: the heading says what such a note is (a note Community Applications keeps for the app; the Apps tab shows it under "Attention:" in the app's info) and why it is here. A note about Privileged or host network is checked against your settings: "Your settings run it with Privileged, so this note applies", with the template's own reason quoted where its description gives one, or "does not apply to your container".
- Every tag on an app's line (ex. moderation, other, auto-updated) and "matched by address / image / image on another registry" has a tooltip that says what it means.
- Fix: Default differs showed your value in both rows, ex. "2048M" and "2048M". The rows now show the old default and the template's default under "Default", and your value is on its own line, ex. "Your value: 2048M (not changed)". When your value is already the new default the card says so; two sizes such as 2048M and 2G are named as the same amount when 1G counts as 1024M.
- Plugins tab: a plugin that asks for a deprecated plugin now says which command it needs (python3), whether this server has it and which plugin brings it, and links to the related Shared command finding.
- Plugins tab: every shortened path or package name shows its full path on hover and on keyboard focus.
- Plugins tab: texts name other findings by the tag and heading on the page, never by internal names.
- Fix: Extra Parameters with a file name pattern (ex. --env-file /boot/config/envs/*.env), a {a,b} list or a ~ for a home folder are not compared, since the shell changes them; before, an upgrade could write the pattern back as a literal name. Two --mount options are told apart by their target, and a backslash inside double quotes stays where the shell keeps it, ex. "REGEX=\d+". --privileged=false counts as not Privileged.

## 2026.12.11c
- Fix: the Plugins tab wrote times as they were at the check: "next Thu 00:30" for a Timetable overlap and "54 min ago" for a flash write still said that two days later. The check now stores the time, and the page writes it out when you look, with its date and age, ex. "written Thu 2026-12-10 00:22 (42 h ago)". The header says how old the report is, and a report older than a day says that schedules, flash writes and plugins may have changed since. A report from an earlier version says its times are as they were at the check.
- Fix: "schedule overlaps (from Timetable)" listed advice that is not an overlap, ex. "The array does not start by itself after a reboot", which names every job that needs the array. Only Timetable's overlap findings are counted now.
- Fix: with a Timetable from before 2026.12.11a, overlaps with a scrub or balance of a pool that is gone, or of a disk that has another file system now (a btrfs balance of an xfs disk), were listed. They are left out, and a note counts them.
- The Timetable finding names the Timetable version and the check it comes from, and the flash finding says "in the hour before the check".

## 2026.12.11b
- Fix: a check that ended while the page asked for its state could be shown as "The last check stopped without finishing." The page now asks the lock first and reads the state after it. A check that starts in between shows as running.
- Fix: a check that ended at once (for example with no feed) had its own error replaced by "Starting", so the page said it stopped without finishing. "Starting" is now written before the check runs.
- Fix: Plan and Open read the report once. A check that ended between two reads could still pair the findings of one run with the field data of the next. Now that answers "Press Check now".
- Fix: the 60 seconds for asking the registries now include the requests of the last image asked; before, that image could add up to 15 seconds. An answer cut short by the 60 seconds is not kept, so the next check asks again. Looking up a registry's address is not counted in the 60 seconds.
- Fix: in Unraid 6.12, which has no theme colours, the focus ring of the buttons in the walk through the differences (the answers, Next difference, Finish, Compare with another field) took the button's own orange text colour, 2.1 to 1 on the white page. It is grey there now, 3.5 to 1 or more on the 6.12 pages; in 7.x it stays the text colour.

## 2026.12.11a
- Fix: the Plugins tab read whether a scan was running twice. A scan that ended between the two reads showed "Checking" with the button off and never updated until you reloaded the page. It is read once now.
- Fix: the focus ring (the outline around the button or row you reached with the keyboard) was the warning orange, 2.2 to 1 against white in a theme without Unraid's colour variables, too faint to see. It is the text colour now.
- Fix: a registry that does not answer could keep Check now busy for many minutes, up to 15 seconds for each changed image. The check now asks the registries for at most 60 seconds in all. An image it did not get to shows "unknown" and is asked again at the next check.
- Fix: a template check that was killed (out of memory, for example) showed the page as idle, with the old report and no word. The page now says "The last check stopped without finishing." The state comes from the lock the check holds, no longer from a process number that can be reused.
- Fix: the report and the field data it is matched with (the names, defaults and flags that go into the form) are written as a pair with one generation id, the data first. A request in between, or a failed second write, no longer mixes the findings of one run with the field data of another: it answers "Press Check now".
- Fix: the time stamp of a saved template is taken before the file is read, so a change during the read is noticed and the plan says "Old settings changed".
- Fix: Open no longer shows Unraid's form when the upgrade could not be recorded (for example the flash drive is full). It says so, because nothing would have followed the Apply. Cancel says the same, and a half-written temporary file is removed.
- Fix: an answer to "same field?" is applied to the finding pair it was given for: the id of a renamed variable includes the saved name, and a Path is never paired with a Variable. Changed ids bring back a renamed variable you had dismissed once.
- Fix: extra parameters with a dollar sign or a backtick inside double quotes are not tried in the diagnosis, as Unraid's shell would expand them.

## 2026.12.07b
- Plugins tab, new checks: a plugin's package that replaces one of Unraid's own files (Radeon-TOP's amdgpu.ids, LTFS's ICU links), and such a file missing after the package was removed. Unraid lists no owner for most of its files, so removing the package deletes the file until a reboot.
- System folders such as / and /usr that are not owned by root or are writable by group or others, which makes sshd refuse key logins, and plugin packages known to set them so when installed (LTFS 2025.01.22, Network Stats 2022.08.25).
- A package two plugins bring, where removing the plugin of the copy in use takes it from the other one until a reboot (net-snmp of SNMP and NUT v3), and Network Stats next to Data Volume Monitor, which stops Data Volume Monitor's install at the next boot.
- Perl modules in a plugin's package built for another perl than the server's, which perl refuses to load (SNMP's NetSNMP modules on Unraid 7.4.0), and pip or pip3 that install for another python3 than the one that runs (Python Toolkit's pip next to Cache Mover's python3).
- A check that Fix Common Problems runs itself is not repeated: the page gives it one line that points to Fix Common Problems' results. Without Fix Common Problems, or with a version that lacks the check, the finding is shown here and says so.
- Findings about a known plugin say which plugin version they were seen in. A newer installed version still gets the finding, marked as not yet checked in that version.
- What to do names the cause, such as a command or package that one plugin owns and others depend on, and the step on Unraid's own pages, instead of pointing to another plugin.

## 2026.12.07a
- New Plugins tab: looks for plugins that get in each other's way, or in Unraid's. It runs only when you use its Check now button, changes nothing and wakes no disk: it reads plugin files, package records, settings under /boot/config, /proc and /sys, and opens nothing under /mnt or /dev.
- It looks at: commands one plugin brings and others use (python3, perl, node), what Community Applications says about each plugin, known pairs that should not run together, Unraid files changed by plugins, two plugins on one setting, driver settings, schedules at the same minute, flash writes, two plugins on one port, leftovers, and how many plugins poll drives.
- Each finding says what was found, why it matters, an example, what you can do on Unraid's own pages, how to undo it, and its sources with the date they were read. Nothing is changed for you.
- A deprecated plugin with no successor named by Community Applications lists other maintainers' versions with facts from the feed (in Apps since, version, downloads, minimum Unraid). None is recommended; the choice is yours.
- The knowledge base ships with the plugin and is never downloaded. Every entry has public sources and a date by which it is read again; an entry past that date is marked on the page.
- Copy report gives a text to paste in a support thread: the names and versions of plugins listed in Community Applications, the Unraid and Chronostasis versions, and the finding ids. No paths, settings or names of private plugins.

## 2026.11.16a
- An image difference now says whether each image can still be pulled. Chronostasis asks the two registries anonymously, the way docker pull does, and keeps each answer for 6 hours.
- When your image can't be pulled any more and the template's image can, the guide says the template's image replaces it and shows how to change Repository. Example: vdsm/virtual-dsm on Docker Hub, now ghcr.io/vdsm/virtual-dsm.
- When the template's image can't be pulled and yours can, the guide says your setting is the working one and that the template needs an update from its author.
- A registry refuses a removed image and a private one the same way, so Chronostasis never says an image was deleted. With a login stored for that registry, or no clear answer, the old wording stays.
- The registry check only connects to public addresses, follows no redirects, and asks for a token only at the registry itself or its own token service (auth.docker.io for Docker Hub, ghcr.io for lscr.io).

## 2026.11.12a
- Hardened against hostile template data: values from the Community Applications feed, the template history index and template files are checked for type, length and characters before they are used, and links must be http or https.
- The template history index is refused when its download is over 16 MB or it unpacks to over 96 MB (a gzip bomb), and entries that do not fit its format are dropped.
- The feed download stops at 128 MB. Saved templates over 1 MB, or with a DOCTYPE, are not read.
- Backups and saved templates are only opened from their own folders, never through a symlink.
- Moderator comments are shown as plain text, with markup and encoded markup removed.
- A template field with a double quote in its default, name or target is left out of the upgraded settings, and the Finish step says so: Unraid's form does not escape it there.

## 2026.11.08a
- Template history now comes from the Unraid App Chronicle index (luuvasara.github.io/unraid-app-chronicle), rebuilt daily. The previous address no longer serves an index.
- Reads index formats 1 to 3.

## 2026.11.07f
- The Finish list names the kept variable correctly.

## 2026.11.07e
- A variable that keeps its name but has a new target in the template is a rename again, counted as something to check: for a variable the target is the setting name the app reads, so an updated app no longer sees your value under the old name.
- The walk-through offers to move your value to the new name, or to keep the old variable as it is. Upgrade moves the value by default and takes the template's description and default for it.
- A path, port or device at a new target is still kept as you saved it and mentioned in one line.

## 2026.11.07d
- The extra networks warning says them, not it.

## 2026.11.07c
- A Device the template leaves for you to fill in is not listed as moved.

## 2026.11.07b
- A field that keeps its name and type but sits at another target in the template is no longer a difference to work through or upgrade. The template author moved it; your setting is kept as it is. Each one is mentioned in one line under the app, for reference.
- A variable with a new target is therefore no longer counted as something to check.

## 2026.11.07a
- Before Unraid's form opens, it says when Apply would remove a memory limit or extra networks from the settings, and why: the form on Unraid before 7.4 has no field for them and saves only the fields it knows.
- It says what to do instead: for a memory limit, add --memory with the limit to Extra Parameters; extra networks can be connected again with docker network connect after Apply.
- Try again, going back to old settings and opening a backup ask first when this applies. Opening anyway is one more click.

## 2026.11.06h
- Your answers survive a page reload, and the walk continues where you left off. They stay in this browser and hold names only.
- Forget my answers clears them.
- Backups of apps no longer on the server are listed, and open in Unraid's form.
- A field whose required flag and default both changed is one row.
- Upgrade counts a confirmed rename once you have seen it.

## 2026.11.06g
- An app upgraded before can be upgraded again.

## 2026.11.06f
- Finish now lists every rename the template confirms, also from the other list.
- The Dismissed list of an app says Bring back too.

## 2026.11.06e
- Every button now has a tooltip that says what pressing it does.
- The two ways through the differences now say what each one holds and why to pick it.
- Add to the report is now a tick box, and it no longer reads like Include it.
- Dismissed now says Bring back, which is what pressing it does.
- A template address difference now reads in use against current.
- Previous and Next now say Previous difference and Next difference.
- Finish now offers two separate next steps, Upgrade and Report, each one app at a time.
- The report holds only what you added to it or asked about. Nothing goes in by itself.
- A moved template address or a different image now says why this plugin leaves it alone and what you can do.
- The text to copy shows the template address in use and the current one.

## 2026.11.06d
- Each field issue now shows old settings above and the template below, with your value carried over, and asks one question.
- Only in old settings: It's my own, or Report it, which adds a question about the field to the text to copy.
- New in the template: Include it, or Leave it out.
- A likely match between a new field and one in old settings is offered as a guess, with the reason. A field that kept its display name reads as moved. Choose another field to compare; a confirmed match is not asked again.
- Finish shows the upgraded settings for each app, old above and upgraded below, and opens them in Unraid's form. Nothing happens until you press Apply there.
- Old settings are saved to the flash drive first, with the exact file shown, Open folder and Download.
- If Apply fails, the error is shown if it can be found, and you can try again with the upgraded settings or go back to the old settings. Both open Unraid's form.
- Looking for the error can create a temporary container with only the image and the extra parameters. It never starts and is removed at once.
- Before Apply it says what the form would change on its own, and it will not open for a Compose container or a network that is gone.
- An app that stays on its own version says so: the comparison is with the current template.
- Values are shown only on your own server; they are never in reports or in anything you copy or paste. Masked fields show as hidden.

## 2026.11.05e
- The count now covers what is worth checking: a required field with no default that your copy does not have, and a variable with a new target.
- A different image, a changed template address and moderator notes are counted as before.
- Every other difference is still there, collapsed under each app as Other differences. A new button goes through them one at a time.
- Work through issues and the text to copy follow the same count.

## 2026.11.05d
- Fields turned off with Docker Template Fields are no longer listed twice. They are shown as turned off and not compared.
- Reuses the feed copy Fix Common Problems keeps; the path used before was never written on a real server.
- Gets the feed from the address Community Applications now uses first.
- The list says plainly that a difference is only a difference.

## 2026.11.05c
- About links to more Unraid plugins by name.

## 2026.11.05b
- Apps set to update through CA Auto Update Applications are marked auto-updated and listed first: their image moves on while the saved template stays. That plugin is optional.
- Saved templates with no container are counted, not compared, with a pointer to Appdata Cleanup Plus.

## 2026.11.05a
- A saved copy with no default is no longer reported as a changed default.
- About lists where to find more Unraid plugins.

## 2026.11.05
- First version: compares the saved template of each Docker container with its current template in Community Applications and lists what differs.
- Work through the differences one at a time, with a diagnosis and links to the app's support, project and template.
- Dismiss what you have checked; it returns if the template changes that item.
- Copy your findings and proposed mappings as text, to post wherever you choose. The plugin sends nothing.
