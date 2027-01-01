=== OpsGate ===
Contributors: opsgate
Tags: site monitoring, security, reports, alerts, uptime
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.10.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress operational intelligence: find what needs attention first, see the evidence, and confirm the result after you fix it.

== Description ==

OpsGate assesses WordPress sites and tells you what to look at first, and why. It is made for site owners, freelancers and agencies.

This plugin connects your site to the OpsGate service. Assessments run in the service. You read a summary in WordPress and the full detail in the OpsGate console at [opsgate.ca](https://opsgate.ca).

= Intelligence =

A connected assessment gives the site a score, and lists what lowers it in order of effect. It covers:

* WordPress, plugin and theme versions, and pending updates
* known vulnerabilities in the plugin versions you have installed
* reachability, response time and HTTPS certificate expiry
* errors recorded in the WordPress and WooCommerce logs, where those logs exist
* read-only checks of the .htaccess file and the uploads folder

= Assurance =

Findings come with their evidence. For a known vulnerability, you see the plugin, the installed version, the published advisory and how certain the match is. If something could not be checked, OpsGate says so. Past assessments stay in your history for the period your plan includes.

= Resolution =

You decide what to do and record the decision in OpsGate. You, or your developer, make the change on the site. A new assessment then reads the site again and shows whether the problem is still there.

= Public check or connected assessment =

**The public check is free.** It looks at your site from the outside: whether it responds, its HTTPS certificate, security headers, DNS, CDN and domain registration. It gives no score, and it cannot see your plugins, themes, WordPress version, known vulnerabilities or pending updates. You can run it from this plugin without an OpsGate account.

**A connected assessment needs a Starter plan or above.** The plugin reports the software installed on the site, so OpsGate can look for known vulnerabilities and pending updates. You also get the score, its reasons and a history of past assessments.

= Plans =

The plugin is free. Prices are in US dollars.

* **Free**, $0: public checks for up to 3 sites
* **Starter**, $12 a month or $120 a year: up to 3 connected sites
* **Pro**, $39 a month or $390 a year: up to 10 connected sites
* **Agency**, $89 a month or $890 a year: up to 50 connected sites, with an attention queue across clients and reports under your own brand

Schedules, history, report formats and alert channels depend on the plan. [Compare the plans](https://opsgate.ca/pricing).

== External service ==

This plugin needs the OpsGate service, operated by Cyber Eclipse in Quebec, Canada. It communicates with `https://api.opsgate.ca`.

**Installing and activating the plugin, and opening its screen for the first time, send nothing.** Fonts and icons are part of the plugin.

**When you run the free public check**, the plugin sends the email address you enter, the site address and name, and the plugin version. OpsGate then reads the site from the public internet. Each email address can check up to 3 sites. Until you connect the site, opening the OpsGate screen again reads the result of that check.

**When you connect the site**, it sends the pairing code, the site address and name, the plugin version, an installation identifier, the address OpsGate uses to read the site, and the administration email address set in WordPress. The screen shows that email address before you connect.

**While the site is connected**, opening the OpsGate screen reads the state of the connection and the latest assessment. After an update of the plugin, or when the address for reading the site has changed, it also sends the plugin version, the installation identifier, the site address and that new address again. **Run new scan** asks OpsGate to start one. For each scan, manual or scheduled, OpsGate requests from the site:

* site name, address and language, and whether it is a multisite
* names, versions, active state and update status of plugins and themes
* WordPress and PHP versions, PHP server type, memory and time limits
* results of the .htaccess and uploads folder checks, with the paths of files that need review
* errors from the WordPress debug log and the three most recent WooCommerce logs, where they exist: type, severity, count, time of the last change of the file, file name with its folder in WordPress, and whether the log could be read and how many lines were

Between scans, OpsGate requests the same report every few minutes to confirm that the site still answers. It does not keep the content of these checks.

**The text of log messages never leaves your site.** The plugin only counts them by type.

**When you choose Open WordPress admin in OpsGate**, the site asks OpsGate to confirm the one-time sign-in.

**Deactivating or deleting the plugin sends nothing.** To end the connection in OpsGate, use the settings of the site there.

**Not collected:** the plugin does not collect the content of your posts, pages and media, customer records, orders or passwords. It adds no tracking or scripts to your public pages.

[Terms of Service](https://opsgate.ca/terms) | [Privacy Policy](https://opsgate.ca/privacy)

== Installation ==

= Install =

1. In WordPress, open **Plugins > Add New Plugin** and search for **OpsGate**.
2. Select **Install Now**, then **Activate**.
3. Open **OpsGate** in the admin menu.

= Run a free public check =

1. On the OpsGate screen, enter your email address.
2. Select **Run free check**. The result appears on the same screen.

= Connect the site (Starter or above) =

1. Create an account at [opsgate.ca](https://opsgate.ca) and choose a plan.
2. In WordPress, open **OpsGate** and select **Get a code in OpsGate**. Copy the code. It works once and expires after 30 minutes.
3. Return to WordPress and select **Connect with Pairing Code**.
4. Paste the code and select **Complete Pairing**.

The site must be reachable from the internet over HTTPS: OpsGate does not send the key of a connection to an unprotected address. A site that runs only on your own computer cannot be assessed as a connected site. See the [connection guide](https://opsgate.ca/docs).

== Frequently Asked Questions ==

= Is the plugin free? =

Yes. The public check is free too. Connected assessments need a paid OpsGate plan.

= Does OpsGate repair or update my site? =

No. OpsGate does not update WordPress, plugins or themes, and it does not repair a site by itself. Recording a decision keeps a record of it. It does not change the site.

= What does "verified" mean? =

A new assessment read the site again after your change and no longer found the problem.

= Does a good score mean my site is secure? =

No. It describes what OpsGate checked at that time. No assessment can find every problem.

= Can I open WordPress from the OpsGate console? =

Yes, for connected sites. **Open WordPress admin** signs you in with a one-time request that expires after 60 seconds. HTTPS is required. It uses the administrator who connected the site; you can choose another one, or turn it off, on the OpsGate screen in WordPress. If the site was connected with an earlier version and has several administrators, choose one there first. Anyone who can use your OpsGate account can use this sign-in, so turn on two-step verification in OpsGate.

= How do I disconnect or reconnect a site? =

End the connection in the settings of the site in OpsGate. To reconnect, get a new pairing code and enter it on the OpsGate screen in WordPress. Earlier results stay in your OpsGate account.

= What happens when I delete the plugin? =

Its settings and connection credential are removed from the WordPress database. Your OpsGate account is separate. You can export or delete its data in the account settings.

== Screenshots ==

1. The first screen after activation: run a free public check or connect the site.
2. A completed public check: six facts read from outside, what the check cannot see, and the next step.
3. A connected site: its recorded condition, score and the areas behind it.
4. What lowers the score, in order of effect, and the software versions read on the site.
5. OpsGate console: which site needs attention first, and why.
6. OpsGate console: a conclusion and the evidence behind it.
7. OpsGate console: the scan after a plugin was updated. It finds no confirmed plugin advisories, and the score is up 7 points.

== Changelog ==

= 0.10.10 =

* New OpsGate screen: the condition of the site, the score with its reasons, and the next step.
* The free public check now shows its result in WordPress, with what was not checked.
* Security: a pairing code is used only when an administrator enters it. A link can no longer submit one.
* Security: sign-in from OpsGate uses the administrator you choose, and appears in WordPress activity logs like any other sign-in.
* Privacy: nothing is sent before you start a check or connect the site. Fonts are included in the plugin.
* Privacy: PHP errors are no longer sent while pages load, and the text of log messages is no longer sent at all. The section External service lists what a scan still reads from the logs.
* Reports, alerts, activity, schedules and credential settings are no longer shown in WordPress. They are in the OpsGate console.
* A copy of a connected site no longer shows the results of the original. When a site answers at a second address, the plugin asks first.
* Works with every permalink structure, including Plain.
* Removed the function that could change the .htaccess file. The plugin only reads it.
* The support export that earlier versions kept in the uploads folder is no longer made, and existing ones are deleted. Where the server refuses that, they are emptied or moved to a hidden folder.
* Fixed: a finished scan shown as queued, a lost connection shown as connected, and a slow answer from OpsGate holding up the page.
* Clearer messages for pairing codes that are wrong, used, expired or made for another site.

= 0.10.9 =

* Refreshed the plugin interface to match the current OpsGate product design.
* Confirmed compatibility with WordPress 7.1.
* No change to connection, scanning, reports, alerts or activity behaviour.

= 0.10.8 =

* Introduced the current OpsGate WordPress companion experience.
* Improved site connection and pairing workflows.
* Added clearer site condition, account and connection context.
* Improved navigation between WordPress and the OpsGate web console.
* Improved connected-site recovery and support diagnostics.
* General reliability and compatibility improvements.

= Earlier releases =

Earlier development releases established the initial OpsGate connection, assessment, reporting, alerting and site-management foundations.
