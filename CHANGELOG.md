# Changelog

Notable changes to **Atelier CMS by AIncient Labs**, newest first. Each entry is a
public snapshot published from the development source.

> Maintainers: this file is the public-facing changelog and is layered on via
> `release/atelier-overlay/`. The topmost entry is the version a release publishes; write it
> first (the release ledger is `release/atelier-deploys.tsv`).

## [0.46.1] — 2027-01-01

**Export works again when a page is archived in one language only.**

### Fixed
- The static export no longer stops with "Broken reference" when a page is archived in one language and still published
  in another. It exports each page only in the languages it is published in. (#60)
- The language switcher and the breadcrumbs no longer link to a page that is archived in that language. The switcher
  leads to that language's front page instead, or shows the language without a link when that page is archived, too.
- "Home" in the menu and the breadcrumbs no longer links to a front page that is archived in that language.
- Lists of posts leave out a post that is archived in the language of the list. Its title was still shown there, with a
  link that did not open.
- A translated page with a full list of posts can be exported: its archive page was missing from the export.
- A menu entry a visitor may not open is left out. It could show up as "Inaccessible".

Each language of a page is still archived on its own: to take a page offline completely, archive it in every language.

### Security
- ImageMagick in the image is updated to 8:7.1.1.43+dfsg1-1+deb13u16 (base image 2027-01-01.12), which fixes
  CVE-2026-140360, CVE-2026-140363, CVE-2026-140364, CVE-2026-140370, CVE-2026-140373, CVE-2026-140374 and
  CVE-2026-140378.

## [0.46.0] — 2026-12-29

**Nobody loses work: settings, reusable blocks and the Library.**
- **Settings are never overwritten unseen.** If somebody else changed the site email, a special page or a header or
  footer option while you did, nothing is published and Atelier names the setting. Publish again to
  use yours, or discard to keep theirs.
- **Reusable blocks are safe with two people.** Whoever saves second is told, with their own words ready to copy.
- **Editors and reviewers can change reusable blocks,** not only create them. In a role you made yourself, allow
  "Block: Edit any media" for that.
- **The Library asks before typed words are lost,** when you leave an image or close the tab.
- **A starting preset is a whole look.** It sets all colours, fonts, corners and shadows, so text stays readable on
  every site.

### Changed
- After the update, a tab that was open before asks to be loaded again. Copy what you typed first.
- A language cannot be removed while a reusable block has a draft waiting in it, as was already so for pages.

### Fixed
- Dictation works on live sites. Until now the web server in front of the site blocked the microphone. A site run with
  the Manager gets this with Manager 0.20.3, not with this update. If you run your own Compose files, set
  `microphone=(self)` in the three lines of `edge.conf` that name it, and restart `edge`.
- A static export or a frozen copy of the site stops when the disk is full, says so and removes what it wrote. Before,
  cut-off pages and pictures could pass for a finished copy.
- A new page or a reusable block with a title of more than 255 characters is refused with that reason. Before, saving it
  failed with an unexplained error.

## [0.45.0] — 2026-12-28

**Work on a page together, and nothing gets lost.**
- **Edit pages and the brand together.** Everybody who opens a page, the assistant included, works in one
  shared draft. You see who is writing, edits arrive within seconds, and nobody takes the page over
  from anybody. The same goes for Identity.
- **See what goes live before it does.** Publish first lists what changes for visitors and who changed it.
- **A way back.** "Earlier versions…" puts an old version of a page or of the brand into the draft.
- **Keep writing while the assistant works.** Your next messages wait in a list and go out in order; you can
  still change or remove them. A lost connection no longer loses a message or its answer, and Stop
  ends the assistant after the step it is on.
- **Your fonts always come from your own site.** Choose any Google font and Atelier downloads it with its
  licence, so visitors never contact Google for it.
- **Section forms are quicker to use:** colour swatches, a grid of icons, rows that fold, and buttons for bold,
  italic and links. Component packs can describe their own form fields.
- **You decide how long records of the assistants are kept,** under "Assistant records" in the administration.
  They stay for ever unless you change it.
- Suggested models: Claude Sonnet 5.6 and Gemini 4 Hydrogen, with current rates. Your chosen models don't change.

### Changed
- After the update, a tab that was open before asks to be loaded again. Copy what you typed first.
- Font delivery from Google is gone. An update downloads the fonts your site uses. If visitors see a frozen
  version, freeze the site again after the update.
- A page in review or archived is read-only for administrators too. Take it back to draft first.
- Container logs are limited to 50 MB each. Compose files you wrote yourself don't change.

### Fixed
- Updates keep the roles you made yourself. Every update deleted them until now. The update to this version
  keeps them too.
- An update that is interrupted, by a restart for example, finishes at the next start. With too little disk
  space it stops before it changes anything.
- Assistants work with Gemini models again.
- Images up to 20 MB can be uploaded; above 2 MB it failed until now.
- One faulty component of a pack no longer takes down the whole site.
- A deleted conversation can be taken back for ten seconds.
- Publishing the navigation no longer undoes what a colleague published.
- A section's menu works from the keyboard.

### Security
- Links in sections accept only web addresses, paths, places on the page, and email and phone links. A
  `javascript:` address was accepted before.
- league/commonmark 2.11.5 and league/html-to-markdown 5.2.7 (medium). guzzle 7.19.1 and twig 3.32.1 already came
  with 0.44.1.

## [0.44.1] — 2026-12-21

### Security
- guzzlehttp/guzzle is updated to 7.19.1 (was 7.19.0): fixes GHSA-jxpx-53gf-mvvw.
- twig/twig is updated to v3.32.1 (was v3.31.1): fixes CVE-2026-156287.

## [0.44.0] — 2026-12-18

**Your own analytics, card colours, and GitHub Pages in a subfolder.**
- Connect your own analytics in **Settings → Analytics**: Umami, Plausible, Matomo, Google
  Analytics, PostHog or another service. Nothing loads, and no request reaches the service,
  until the visitor accepts analytics in the cookie banner.
- Pricing, features, testimonials and team sections have a **Card tone**: give the cards their
  own colour, for example inverted cards on a brand-coloured section. **Automatic** keeps the
  look you have now.
- Choose 1, 2, 3 or 4 **Columns** for a pricing section.
- **Duplicate section** in a section's menu copies it, with everything in it, right below.
- A static export for an address with a path, such as a GitHub Pages project site
  (`https://you.github.io/mysite`), now works there: every link, image and stylesheet starts
  with `/mysite/`. An export that produces no pages now fails with a reason instead of
  finishing empty.
- The assistants are more dependable: clearer conversation names, and the docs check keeps
  useful links when it rewrites an answer.

### Changed
- Updating from a version older than 0.43.0 takes the site through 0.43.0 first. The Atelier
  app does this for you; a site updated by hand is refused, untouched, with the steps to take.

## [0.43.0] — 2026-12-17

**Calmer motion, links that lead somewhere, and site search removed.**
- The console moves with more care. Menus grow out of the button you clicked, dialogs and side
  sheets fade or slide in and close quicker than they open, and every button shows the press at
  once. Opening a conversation shows its history straight away. Switching sections no longer
  flashes the conversation you left, and a new empty chat shows no scrollbar. With "reduce motion"
  on in your system, nothing slides or grows, but short fades stay.
- The page assistant no longer makes up link addresses. Every link it writes must lead to a page
  on your site, a section of the same page, an outside address or a path that answers. If none
  fits, it leaves the button without a destination and asks where it should go. **Checks** warns
  about a button without a destination until you give it one.
- Every page has a meta description. A page with none of its own gets one from its content,
  under 155 characters, and it follows your edits. A description you write still wins.
- The page assistant is more reliable: it can change a section it just added, fixes in-page links
  that would jump nowhere, and finds images by the words in their alt text in any order.
- Suggested models: OpenAI's GPT-6 and Gemini 3.8 Flash, with updated rates (including Gemini 3.6
  Flash's regular price, before its introductory price ends on 31 December).
  `gemini-2.5-flash-image` is no longer suggested; Google shuts it down on 2027-03-15. Your chosen
  models don't change.

### Removed
- **Site search.** The search box in the public header and the search pages are gone, along with
  four other unused core modules (REST, serialization, basic auth, and the summary text field).
  The console only accepts the signed-in browser session. This release is a required step:
  later updates take a site through 0.43.0 first.

### Fixed
- Sites on Atelier 0.4.2 or older can update again: they now pass through 0.5.1 on the way.
- Saving an image with very long alt text (over 512 characters) or name (over 255) says so,
  instead of showing a database error.

### Security
- Drupal core 11.5.1 (SA-CORE-2026-020, JSON:API information disclosure). Atelier does not
  enable JSON:API, so sites were not exposed.
- symfony/http-client, symfony/cache and symfony/expression-language 8.1.15: 13 advisories,
  including HttpClient credential leaks across origins and to proxies.
- OS packages updated (base image 2026-12-17.11): fixes CVE-2026-150246 in `passwd`.

## [0.42.0] — 2026-12-15

**Choose between same-name components, and swap every page at once.**
- When a component pack ships a component with the same name as one of Atelier's (say, both have
  a `testimonials`), choose which one pages get in **Site → Components → Same-name components**:
  Atelier's everywhere, the pack's everywhere, or per page kind. With no choice the pack's is
  used, as before, and updates never reset your choice.
- **Swap all…** moves the pages that still use the other component. It shows a preview first,
  per page and language: what each page would lose and what stops it (someone is editing it, or
  a section's component is no longer installed). Each swapped page gets a new revision you can
  restore, with every section in the same place; skipped pages are listed, and running it again
  picks them up.
- When a page has to switch components before an edit, the chat's preview card now says so in
  plain words, and **Checks** points to Swap all.
- Pack authors: `drush atelier:pack-validate` warns when a pack component shares a built-in's
  name, and `drush atelier:components` lists the site's components and where each comes from.
- The library Atelier uses to talk to AI providers is updated. Nothing changes in how the
  assistant behaves; we checked it against our own test asks before and after.

### Security
- composer/installers is updated to v2.4.0 (was v2.3.0): fixes GHSA-cq4x-wmwc-7frq.

To update, run `atelier app update`.

## [0.41.0] — 2026-12-14

**Slides: a picture behind your headline, and chat edits that keep your settings.**
- A new section, **Slides**, puts a full-width picture behind the heading, text and buttons. One
  slide makes a hero band; two to six step through as a carousel (arrows, dots, keys, swipe), and
  autoplay is opt-in. A wide banner is shown whole, anything else is cropped around its focus
  point, and the text sits on a dark scrim so it stays readable on any picture.
- When the assistant edits one slide, pricing tier, card or question, everything it didn't touch
  stays as it was, including settings you made in the studio such as a slide's Fit and Overlay.
- Translations follow the original page: a new picture, price or row reaches every language,
  while each language keeps its own words.
- **Checks** points out a Centered hero whose image is never shown, and suggests Slides instead.
- The assistant's instructions are about a third shorter, so every page edit costs less, and it no
  longer removes jump links (`#pricing`) it has just set.

To update, run `atelier app update`.

## [0.40.0] — 2026-12-13

**Choose what every crop keeps in view, and get more from Checks.**
- In the Library, click an image's subject (or move the point with the arrow keys) to set its
  focus point. Every crop of that image, on every screen size, keeps the subject in frame.
- Small images are no longer blown up past their own size to fill a large layout.
- An OpenAI-compatible endpoint such as LiteLLM or OpenRouter can now make pictures: the picture
  models it serves (for example `gemini-2.5-flash-image`) appear under **Model roles**.
- **Checks** warns about heading levels: no main heading, more than one, or a level skipped on
  the way down.
- **Checks** also lists sections a page can't show because their component is gone (say, after
  a component pack was removed). The next edit removes them, so put the pack back first to keep
  them.
- **Review in Navigation** now opens the menu you just added a page to.
- The Brand studio's font pairings preview in their real typefaces again.
- The app serves at most 16 requests at once and queues the rest, so a burst of traffic can't
  run it out of memory. The web installer, which Atelier never uses, is switched off.
- A component pack mounted in a development setup no longer stops every update.

To update, run `atelier app update`.

## [0.39.0] — 2026-12-12

**Pick images, pages and links faster, and let the assistant draft your navigation.**
- Every image, page and block field is now one compact row with a thumbnail. Click it to
  choose: images open in a large grid, pages and blocks in a small list. Its **⋯** menu
  replaces, edits or removes the choice.
- Links have one **Link to…** box. Type part of a page's title or address and choose it, or
  type an address such as `/about`, `#faq` or `https://…`; the box says which one it is.
- Draft pages can now be picked as link targets and special pages, marked **Draft**, with a
  note that visitors won't see the link until the page is published.
- In **Navigation & Pages**, ask the assistant to add, rename or remove menu links, or to set
  the front, not-found and access-denied pages. It shows the changes on a card; nothing changes
  until you **Apply** them and **Publish**.
- The assistant finds the image or page you describe more reliably, and links to pages however
  you name them (title, address or link).
- Choosing an image, such as the site logo, no longer takes minutes to show the library.
- If an update can't finish, the site now shows a short "Back soon" page instead of running the
  new version on data it didn't update. Atelier Manager, or the console's one-click update, puts
  the previous version back; the one-click update now does so reliably on Docker's containerd
  image store too.

To update, run `atelier app update`.

## [0.38.1] — 2026-12-12

**Updates no longer fail on a site whose front page isn't published yet.**
- An update stopped and put the site's data back when the page chosen as the front page had
  never been published, even though the update itself had worked. A front page that is still a
  draft, or that was deleted, now gets a note in the update log instead. The site updates, and
  the front page behaves as it did before.
- **Navigation & Pages → Special pages** now warns when the front page you pick isn't
  published: until you publish it, visitors to your site's address get the access-denied page.
  You can still choose it.
- Fixes a text-format setting that always showed as changed after updating to Drupal 11.5.

To update, run `atelier app update`. If an earlier update to 0.37.0 or 0.38.0 stopped on your
site's front page, this update goes through.

## [0.38.0] — 2026-12-12

**A site structure view you can work in, and Redirects in a room of its own.**
- **Navigation & Pages → Structure** now uses the full width next to the chat. Each page is one
  line with its title and address; select it to change its address, move it or add a page
  under it, right there in the list (on a phone or tablet it opens as a sheet).
- Moving pages is clearer. While you drag, a line and a label say where the page will land:
  before or after a page on the same level, or inside it as a sub-page. With the keyboard,
  **Alt** and the arrow keys move the focused page.
- Fold branches away, and use **Find a page** to narrow a large site to the pages you need.
- **Special pages** (front page, not-found and access-denied pages) is now a view of its own,
  next to **Structure** and **Header and footer**.
- **Redirects** is a new room in the **Site** menu, with its own chat. Ask for redirects in
  plain words, one or a whole group at a time: the assistant lists every change it proposes,
  and nothing is saved until you press **Apply**.
- After you publish address changes, a **Review in Redirects** link takes you straight to the
  redirects that were created. When you send an address visitors couldn't find to a page, you
  pick it from your site structure.

**Updates**
- Drupal core 11.5.0.

**Security**
- The Coffee module 2.0.2 fixes a cross-site scripting issue (SA-CONTRIB-2026-357).
- The Markdown library is updated to 2.10.12, which fixes three issues where crafted text could
  make rendering very slow.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.37.0] — 2026-12-11

**A second logo for dark backgrounds.**
- In **Identity**, add an optional **Logo for dark backgrounds**: a light version of your logo.
  Your site shows it wherever the background behind the logo is dark (the footer, on most
  brands, and the side panel of the sign-in and maintenance screens), and your usual logo
  everywhere else. Change a colour and the right logo follows.
- The live preview now shows a logo you have picked before you publish it, and swaps between
  the two logos as you try colours.
- The logo settings are grouped by **Header** and **Footer**. A new **Show** setting starts on
  **Automatic**; choose a logo by hand where the colour can't decide, such as a see-through
  header over a photo.
- Logos show whole in the picker, and the logo for dark backgrounds sits on a dark tile.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.36.1] — 2026-12-11

**Half-filled sections no longer break the page preview.**
- Adding a pricing section before it has any tiers showed "Couldn't render the preview" instead
  of the page. The same happened to an FAQ question without an answer and to a testimonial
  without a quote. These sections now preview, and publish, while you fill them in.

**Security**
- OS packages updated: Apache 2.4.72 fixes CVE-2026-130807, CVE-2026-137827, CVE-2026-138782 and
  CVE-2026-141404; ImageMagick fixes CVE-2026-123273.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.36.0] — 2026-12-11

**Pictures on pricing tiers, and a Fit choice for the split hero.**
- Pricing tiers can show a picture across the top of each card. The section's **Fit** chooses
  **Whole** (the full picture inside the frame) or **Crop** (the frame filled, cut around the
  picture's focal point). When some tiers have a picture and others don't, prices and buttons
  still line up, and "Most popular" sits on the picture's corner.
- The split hero takes the same **Fit**: **Whole** shows the picture at its own shape, no taller
  than most of the screen; **Crop** keeps the 4:3 frame. Existing heroes look as before; new ones
  start with Whole.

Fixes:
- On the brand colour background, the featured pricing tier is visible again.
- When every brand font ships with Atelier, **Settings** now says the fonts are served from your
  site, instead of promising a consent banner that isn't needed.
- The "someone is editing this page" banner names the room ("in Pages") instead of an internal
  name.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.35.0] — 2026-12-10

**Page addresses follow your site structure, with breadcrumbs and redirects.**
- Arrange every page in one tree in **Navigation & Pages → Structure**. A page's address follows
  where it sits: Web design under Services lives at `/services/web-design`. Before you publish, you
  see every address that will change, and each old address keeps working as a redirect.
- Nested pages can show a breadcrumb trail (`Home › Services › Web design`), switched in
  **Header and footer**.
- A new **Redirects** view lists every redirect, lets you add your own or import a spreadsheet of
  old addresses, and shows the addresses visitors could not find, so you can send each one to a
  page.
- Redirects keep working on a frozen site and in a static export, which now carries them for
  Netlify, Cloudflare Pages, Vercel, nginx and Apache.
- The Navigation & Pages assistant can place pages for you; you still review the address changes
  before publishing.
- `sitemap.xml` now lists your pages, in the order of your structure.

Fixes:
- After an update, visitors' browsers now load the new styles straight away. Before, a browser
  could keep the previous version's stylesheet, which showed the header's Menu button on desktop
  next to the normal links.
- A pricing tier's **Features** are shown again. In the editor, Features takes one item per line
  and **Featured** is a checkbox; features saved before this release appear without re-saving.

Nothing moves when you update: existing pages keep their addresses and the header stays as it
was. When you are ready, **Update addresses** in the Structure view lists every change before
applying it. Breadcrumbs start switched off on updated sites. On a desktop-app install, update the
Atelier app as well so a frozen site answers moved pages' old addresses.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.34.2] — 2026-12-09

### Security
- OS package libc-bin is updated to 2.41-12+deb13u6 (was 2.41-12+deb13u5, base image 2026-12-08.9): fixes CVE-2026-84243.
- OS package libc6 is updated to 2.41-12+deb13u6 (was 2.41-12+deb13u5, base image 2026-12-08.9): fixes CVE-2026-84243.

## [0.34.1] — 2026-12-09

**Gallery and grid images download at the size of their tile.**
- Each picture in a gallery or grid now downloads at the width of its tile instead of the full
  screen width. On a laptop, a tile in a three-column gallery is about a tenth of its old size,
  so pages with galleries load much faster. Your pages look the same.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.34.0] — 2026-12-09

**Pictures can show whole, not cropped, and images download smaller.**
- Image, content and gallery sections have a **Fit** setting: **Crop** fills the frame as
  before, **Whole** shows the picture at its own shape. New sections start as Whole, so a wide
  photo or a screenshot is no longer cut off. In a gallery grid, Whole keeps even tiles with each
  picture fitted inside. Sections you already have keep their look. Ask the assistant to "show
  the whole picture" or "crop it", or change Fit in the section's settings.
- Logo rows have a **Size** setting: small, medium (today's size) or large.
- Single images download at the width they are shown, not the full screen width: a half-width
  image on a laptop screen is about a quarter of its old size.
- The page editor's **Canonical URL** field now says it does not change the page's address, and
  warns when it points at another page of your site.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.33.2] — 2026-12-08

**The header menu works on phones.**
- On screens narrower than 768px the header menu disappeared, so visitors on a phone could only
  reach your home page. The header now shows a **Menu** button there. It opens all your header
  links in one list, with child links indented under their parent. It works without JavaScript,
  and Escape or a tap outside closes it. The header looks the same as before on wider screens.

**Security**
- OS packages updated: libde265 1.1.3 fixes CVE-2026-88373, a flaw in HEIC image decoding.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section. If your site is frozen, choose **Freeze now** after updating: visitors keep
seeing the old snapshot until you do.

## [0.33.1] — 2026-12-05

**Updated system packages, including OpenSSL.**
- The Atelier image now builds on an updated Debian base with OpenSSL 3.5.10, which fixes
  high-severity OpenSSL vulnerabilities present in 0.33.0.
- The page editor's preview answers a malformed request with a clear error instead of a server
  error.

Nothing changes on your site. To update, run `atelier app update`, or re-run the installer as
described in the quickstart's **Upgrade** section.

## [0.33.0] — 2026-12-02

**Releases are built, checked and approved on GitHub.**
- Every Atelier release is now built, tested and signed on GitHub, in public, and published only
  after a maintainer approves it there.
- Security fixes in the packages Atelier is built on (Drupal, Symfony and the rest) now ship as
  small patch releases that change only those packages, with a Security section saying what each
  one fixes.
- The console's API answers a malformed request with a clear error instead of a server error.

Nothing changes on your site. To update, run `atelier app update`, or re-run the installer as
described in the quickstart's **Upgrade** section.

## [0.32.3] — 2026-11-29

**Current models and their prices.**
- Atelier now knows what Claude Opus 5.5, Sonnet 5.5 and Haiku 5.5, Nano Banana 2.1, Gemini 3.1
  Flash-Lite Image and Mistral Large 4 cost. Calls to them were recorded without a cost, so the
  usage page under-reported your spend. Rates you have set yourself are kept.
- The model profiles (Best value, Balanced, Best quality) now suggest the Claude 5.5 models,
  Gemini 3.1 Flash-Lite Image for pictures and Mistral Large 4. Google, Mistral and OpenAI have
  deprecated the image, Mistral and fast OpenAI models the profiles suggested before, and the
  pickers now mark those models as not recommended.

The models your site already uses do not change. A profile only suggests models when you apply
it, so nothing switches until you do.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.32.2] — 2026-11-27

**The newest Claude models work.**
- The model picker offers every Claude model your Anthropic key can use, but Atelier only
  accepted the ones it already knew about. Choosing a newer one, such as Claude Sonnet 5.5 or
  Claude Haiku 5.5, stopped the first chat with "Anthropic does not offer … to this key". Atelier
  now uses any model the picker offers, as it already did for OpenAI, Mistral and Gemini.

Nothing else changes: your pages, settings and content are not touched.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.32.1] — 2026-11-25

**Security update for Drupal core, Symfony and the CSV library.**
- Drupal core is updated to 11.4.14. This fixes an access bypass that the Drupal security team
  rates highly critical (SA-CORE-2026-019).
- The Symfony components Atelier runs on are updated to 7.4.24 and 8.1.12. This fixes the flaws
  published on 25 November, among them ways to make the expression parser and CSV decoding hang
  or crash a process, and generated links or HTTP client credentials that could reach another host.
- league/csv is updated to 9.29.1. This fixes a denial of service in its character-set conversion.
- The image is built with Composer 2.11.3.

Nothing else changes: your pages, settings and content are not touched.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.32.0] — 2026-11-24

**Security update for the template engine and system libraries; the old component ids retire as announced.**
- Twig, the template engine every page renders through, is updated to 3.31.1. This fixes ten
  published flaws, among them one where a variable could skip HTML escaping.
- Operating-system packages are updated: the Kerberos libraries get Debian's fix for six flaws
  rated high.
- Component packs: the old built-in ids `aincient_pages:<name>`, which kept working since 0.30.0,
  are gone. Use `atelier:<name>`. `pack-validate` now rejects a pack that still uses an old id or
  a page kind with bare component names, and names each file to fix. Sites without packs see no
  change, and your pages and settings are not touched.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.31.0] — 2026-11-22

**Component packs can bring their own version of a built-in section. Your site looks and works the same.**
- A pack may now ship a component with the same name as one of Atelier's built-in sections,
  for example its own **Testimonials**. Your site then offers the pack's version for new
  sections, and pages that already use the built-in keep it and look exactly as before.
- A page uses one version or the other, never both. Before the assistant changes a page that
  still uses the built-in, it asks whether to switch that page's sections to the new version
  and tells you which of their fields the new one doesn't have. A page type that lists the
  built-in by name keeps offering it.
- The update changes nothing stored in your site. On a site without such a pack, nothing changes.
- **If you build packs:** see [Component packs](https://aincient-labs.com/docs/component-packs#sharing-a-name-with-a-built-in)
  for which names a pack may share and which stay Atelier's.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.30.0] — 2026-11-21

**Built-in components get their own namespace. Your site looks and works the same.**
- Atelier's built-in components move into their own `atelier` module, so each one now has a
  full id such as `atelier:hero`. This prepares for component packs that bring a component
  with the same short name as a built-in.
- The update rewrites the component names stored in your pages and blocks once, in every
  revision and language. On a site with a long edit history this makes the first start after
  the update a little slower. If anything goes wrong during it, the update rolls back to the
  database as it was and your site keeps running the previous version.
- A section whose component no installed module provides is kept, not deleted, and comes back
  if you install the module that provides it.
- **If you build packs:** old `aincient_pages:<name>` ids in your components and templates keep
  working until 0.32.0, with a warning; `pack-validate` lists every file to change. Page kinds
  name components by full id. See [Bring your own components](https://aincient-labs.com/docs/bring-your-own-components).

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.29.3] — 2026-11-21

**Security release. Update now.**
- PHP is updated to 8.4.28 (Debian 8.4.28-1~deb13u1). This fixes nine flaws in PHP, five of
  them rated critical, including session-handling bugs that can lead to remote code execution.
- Nothing else changes: same Drupal, Apache and PostgreSQL client versions as 0.29.2. The update
  downloads the new system-packages layer once (about 66–68 MB).

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.29.2] — 2026-11-19

**Smaller updates from the next release on.**
- The image's operating system packages now come from a separate, signed base image that only
  changes when the system packages need a refresh. Until now every update downloaded a new copy
  of them (about 56 MB). From the release after this one, an update downloads only what changed
  in Atelier itself.
- This update still downloads the system packages once (about 56–59 MB), as previous updates did.
  The site itself is unchanged: same Drupal, PHP, Apache and PostgreSQL client versions as 0.29.1.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.29.1] — 2026-11-18

**Security release. Update now.**
- Drupal core is updated to 11.4.13. This fixes a critical flaw that can let an attacker use the
  installer to take over a site (SA-CORE-2026-017), and a moderately critical deserialization
  weakness (SA-CORE-2026-018).
- The image's Apache web server (2.4.71) and PostgreSQL client libraries (17.12) are updated to
  Debian's latest security fixes.
- The database service now restarts with Docker, like the app and edge services.
- Dropdowns in dialogs no longer cut off their text.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.29.0] — 2026-11-14

**The General assistant answers from the Atelier docs, and checks its answers.**
- The docs ship inside Atelier. Ask the General assistant how to do something, or whether Atelier
  can, and it looks it up in the docs and links the page it used.
- Before you see an answer, a second check compares it with the docs and removes anything they
  don't say, such as an invented menu, feature or workaround. When the docs don't cover something,
  the assistant says so and links the closest page instead of guessing.
- The console uses one set of names: the whole workspace is your studio, each part is a **room**,
  and the AI you chat with is an **assistant**. The assistants carry their room's name.
- New docs pages: a Glossary of every name (with the old ones), "What Atelier doesn't do", and
  "Back up and restore".

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.28.0] — 2026-11-13

**Galleries that step through images one at a time, with a full-size viewer.**
- The gallery component has a **carousel** layout: one image at a time, shown whole instead of
  cropped, with previous/next buttons, a counter, arrow keys and swipe. Ask the page assistant to
  "make the images a carousel", or pick the layout in the page studio. Grids look as before.
- A gallery can open its images full size in a **lightbox** (arrow keys to step, Esc to close),
  in both layouts. Both work in exported static sites.
- The assistants use the room names you see in the console (the brand room is now called
  **Identity**), and say plainly that new components come from component packs.
- The image signing key was replaced. Verify images from this release on with the new
  [`cosign.pub`](cosign.pub); `cosign-2026-07.pub` verifies earlier ones.
- Dependency updates, including Drush 13.8.1 and Metatag 2.2.7.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.27.0] — 2026-11-12

**A calmer, more accessible console that works better on phones.**
- The studios and the chat are less cluttered. Sections are separated by thin rules instead of
  boxes inside boxes, the assistant's replies have no bubble, and setup and chat cards follow the
  same quiet look.
- Every control is big enough to hit, and text and icons use one size scale across the console.
- Icons are drawn as images rather than text characters. Links that open a new tab say so to
  screen readers.
- Keyboard focus no longer lands in panels you can't see. Secondary text meets WCAG AA contrast.
- On a phone, Discard folds into the Publish button's menu and Save draft carries the workflow
  menu, so the top bar has room for the studio name. "Navigation & Pages" shows as "Navigation".
- Filters, modes and tabs use one kind of switch across the console.
- Fixed in the page layout: the scroll button hides when you can't scroll, a closed side panel
  casts no shadow, and the Library's top bar wraps instead of overflowing.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.26.0] — 2026-11-11

**Safer console writes, a Discard button for images, and brand fonts that load from your site.**
- **Security:** every console action that changes something now needs a per-session token the
  console sends for you, so another site on the same domain can't trigger one through your browser.
  A chat thread, and any approval it asks for, now answers only to the person who owns it. Update
  if more than one person signs in to your site.
- Generated and edited images get a **Discard** button on their chat card. A discarded image stays
  in the Library, marked, with **Undo**, and the page assistant stops offering it. An image still in
  use on a page, block, logo or header/footer can't be discarded until it's removed there.
- The fonts of every font pairing in the Brand studio now ship with Atelier and load from your own
  site, so visitors see them without a cookie banner and exported sites include them. Only fonts
  you add yourself still come from Google. The cookie choice is now kept per site, so visitors of a
  site that still uses Google fonts see the banner once more.
- The image assistant makes every image you ask for in a thread, instead of sometimes answering
  "Done" without one.
- The page assistant reports only the changes the studio really made, and names any it refused.
- New sites no longer start with a logo and favicon nobody chose. Existing sites lose that default
  logo only when it points at a missing or non-image item.
- An address or request with an oversized id answers "not found" or "bad request" instead of a
  server error.
- Suggested models point at ids the vendors list today: `gemini-3.6-flash` and
  `ministral-8b-2512`. Models you already chose stay as they are.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.25.0] — 2026-11-10

**Workflow engine 2.7, Drupal 11.4.12, and a smaller, tighter image.**
- The workflow engine moves to FlowDrop 2.7.3 and Drupal core to 11.4.12. Your workflows are
  upgraded in place, and chat workflows you build in the editor keep answering in the console
  without any extra setup.
- **Site-builder admin screens are no longer installed:** Field UI, Menu UI, Contextual links and
  RIFT UI, plus the unused CSV export. Atelier builds pages through the console, and these screens
  could change the site's structure underneath it. The update removes them from existing sites.
  Your content types, fields, menus and roles stay as they are. If you need one back, enable it
  with `drush en field_ui` (or `menu_ui`, …); it stays on across later updates. A module you added
  that depends on one of them keeps it.
- The image no longer ships any test code or test fixtures from Drupal core, modules or
  libraries. Nothing in production ran them, and they were extra surface for scanners and
  attackers.
- Updated modules: Metatag, Schema.org Metatag, Pathauto, Token, Key, ImageMagick, Image Style
  Quality and Focal Point. 403 and 404 pages no longer name your home page as their canonical
  address.
- Tailwind 4.3.5 for page styles. Grey palette colours from the new Tailwind keep passing the
  contrast checks.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.24.0] — 2026-11-09

**A leaner image: half the download.**
- The Atelier image shrinks from 842 MB to 426 MB. It is now built from Debian's own PHP 8.4,
  Apache and ImageMagick packages, with nothing compiled inside it, so these components get
  Debian's maintained fixes and show up by name in vulnerability scanners and the release SBOM.
- Image processing only reads and writes the formats the site uses (JPEG, PNG, GIF, WebP and
  AVIF); every other image decoder is switched off.
- Every update downloads less: the site's code no longer ships twice in the image.

Your site, content and settings are untouched. To update, run `atelier app update`, or re-run the
installer as described in the quickstart's **Upgrade** section.

## [0.23.1] — 2026-11-08

**Security release: Symfony updates.**
- The Symfony components Drupal runs on are updated to 7.4.23 and 8.1.11. This fixes newly published
  Symfony advisories in request handling (http-foundation, http-kernel, routing), the HTTP client,
  the serializer, the validator, filesystem and YAML parsing.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.23.0] — 2026-11-08

**Safer defaults for every new site.**
- New installs get their own random database password instead of a shared default. Existing sites
  keep the password their database was created with; nothing is rotated yet. If you reinstall over
  an existing database, the installer tells you how to keep it reachable.
- The web server in front of your site now sends standard security headers on every response
  (no MIME sniffing, a strict referrer policy, no framing by other sites, no camera, microphone,
  location or payment access), and HSTS when the request arrived over https.
- The first admin password is no longer written to the container log. It is only in
  `private/INITIAL_ADMIN_PASSWORD`, which the installer and the Atelier Manager read for you.
- The site refuses to start without a `HASH_SALT` of at least 32 characters instead of falling back
  to a shared development value. Installs made by the installer or the Manager already have one.
  **If you set up by hand and typed a shorter salt**, replace it before updating
  (`openssl rand -hex 32`). A new salt signs everyone out once and changes image URLs; re-freeze a
  frozen site afterwards.
- The image no longer ships a compiler, build headers or Drupal's own test files: it is 126 MB
  smaller and carries far fewer scanner findings. Its PHP and Composer base images are pinned by
  digest.

**How to stay safe.** A new [hardening guide](https://aincient-labs.com/docs/hardening) covers TLS,
trusted hosts, keeping a site on your own computer, secrets and backups. Security fixes ship as patch
releases for the latest release; report issues privately as described in `SECURITY.md`, or email
security@aincient-labs.com.

To update, re-run the installer as described in the quickstart's **Upgrade** section: it also brings
the new web server rule with the security headers. With the Atelier Manager, `atelier app update`
updates your site, and Manager 0.15.0 brings the new web server rule to existing sites.

## [0.22.0] — 2026-11-03

**Security release: fewer known vulnerabilities in what your site runs.**
- ImageMagick, which resizes and converts your images, is updated to 7.1.2-35. This fixes 13
  vulnerabilities rated High (among them CVE-2026-86420, CVE-2026-93589 and CVE-2026-106565).
- The console's form validation library (zod) is updated to 4.6.7, which fixes a High-rated flaw
  (CVE-2023-54404).
- The database server moves to the current Debian release of the same PostgreSQL 16 with
  pgvector, which drops 36 known Critical and High vulnerabilities of the old image. Your data
  stays: on the first start after the move, your site rebuilds its database indexes for the new
  system libraries (text sorts slightly differently under them), which takes a moment longer than
  a normal start.
- The web server in front of your site moves to nginx's slim image, without the unused tools that
  carried most of its advisories, and the updater is built on a maintained Docker release.
- Three unused add-on modules are no longer shipped in the image.

**Know what you run.** Each release now lists everything it ships in a CycloneDX software bill of
materials (SBOM), attached to its GitHub Release, and the image carries SBOM and build provenance
attestations. Scanner findings that cannot affect Atelier are listed in `vex.openvex.json`. How to
read and scan them: [aincient-labs.com/docs/sbom](https://aincient-labs.com/docs/sbom).

To update, re-run the installer as described in the quickstart's **Upgrade** section: it brings the
new database and web server images too. With the Atelier Manager, `atelier app update` updates your
site, and a Manager release after this one also moves the database and web server images.

## [0.21.0] — 2026-11-03

**A new look for the console.**
- The console, onboarding, the admin pages and the workflow editor take the look of
  aincient-labs.com: paper and ink, thin rules instead of boxes, square corners, IBM Plex Sans
  (served from your own site, no external font requests), and the new Atelier CMS mark.
- Red now only means something is wrong. Selected items, active tabs, focus and the main button
  are ink, and field errors show an icon and words, not only colour.
- Your public site is not affected: it keeps its own brand, fonts and colours.
- Maintenance mode now shows visitors your site's own sign-in style card (name, tagline, logo,
  colours) instead of an unstyled page with a broken image.
- The "Atelier is starting" page shown while your site starts or upgrades has the new look and
  follows the visitor's light or dark setting.

To update, run `atelier app update` (Atelier Manager 0.14.0 or newer also brings the new
starting page to existing installs), or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.20.0] — 2026-10-31

**Faster restarts.**
- Starting your site again on the same version now skips the upgrade work it used to repeat at
  every start (snapshot, database updates, configuration import, cache rebuild, health check),
  which saves about 20 seconds on a small server. A new version, or a database restored from
  another version, still gets the full upgrade. Set `AINCIENT_FAST_RESTART=0` to always run it.
- Settings you changed outside the protected configuration are no longer reset at every start;
  they are still reset when you upgrade to a new version, as before.

To update, run `atelier app update`, or re-run the installer as described in the quickstart's
**Upgrade** section.

## [0.19.2] — 2026-10-29

**Security maintenance release.**
- The web server in front of your site (the `edge` container) moves from nginx 1.28 to nginx 1.30.
  nginx no longer publishes security fixes for 1.28. We know of no way to exploit the recent nginx
  flaws through Atelier's default web server setup, but a site's only public port should run a
  version that still gets fixes. Advisory: ATELIER-SA-2026-002.
- Nothing changes in how your site behaves. If you edited `edge.conf` yourself, read the advisory.

To update, run `atelier app update` (the Atelier manager 0.12.1 or newer moves the web server even
when your site is already on the latest version), or re-run the installer as described in the
quickstart's **Upgrade** section.

## [0.19.1] — 2026-10-22

**Security release. Update now.**
- Drupal core is updated to 11.4.11. This fixes a critical remote code execution flaw
  (SA-CORE-2026-014) and two cross-site scripting flaws (SA-CORE-2026-015, SA-CORE-2026-016).
- The image runs PHP 8.4.27, which fixes the PHP2Shell remote code execution flaws
  (CVE-2026-109618, CVE-2026-109619). The image build now stops if the PHP version is older
  than 8.4.27.
- Rabbit Hole is updated to 1.3.0, which fixes an access bypass (SA-CONTRIB-2026-252). The
  Symfony expression parser is updated to 8.1.9, which fixes a crash caused by deeply nested
  expressions (CVE-2026-109449).
- Suggested model recommendations bundled with an upgrade now take precedence over an older copy
  your site fetched earlier. Suggested rates are added for Mistral Medium 3.5, Small 4, Large 3
  and Ministral 3 8B, Gemini 3.5 Flash-Lite and Nano Banana Pro.

To update, re-run the installer as described in the quickstart's **Upgrade** section. It pulls the
new image and upgrades your site in place.

## [0.19.0] — 2026-10-07

**Arrange your menus by dragging.** In the Header and Footer menu editors, drag a link by its grip
to reorder it, drop it on another link to nest it as a submenu item, or drop it on a breadcrumb to
move it up a level. From the keyboard, **Nest under previous link** and **Move out of submenu** sit
next to Move up and Move down.

**Add a page to a menu from the page itself.** A saved page's rail in the Content studio has
**Add to menu**: pick the main or footer menu and where the link goes. The link is staged in
Navigation & Pages for you to review and publish. If the page is already in that menu, the rail
says so.

**Assistants remember the cards they showed you.** After a list of pages or a brand preview, you can
say "open the second one" on the next turn.

**Upgrades keep your settings.** Rates you entered on **Model rates**, your model preferences and the
studios you switched off in Settings now survive every upgrade, starting with this one. Our suggested
rates still update with each release.

**No more $0.00 for calls Atelier can't price.** A model without a rate, typically one reached through
a proxy or an OpenAI-compatible endpoint, used to be recorded at $0.00, so turn and session totals
looked complete when they weren't. Those calls now carry no cost: the console hides the figure and
says why, the usage dashboard shows a dash, and exports leave the cost empty. Models you marked free
still show $0.00.

- All studio assistants now share one agent engine under the hood. Nothing changes in how they
  behave; it makes them easier to improve together.
- Asking the Checks assistant to "check this page" audits the page you have open, instead of asking
  which page you mean.
- A message sent right after opening a studio no longer disappears from view when your conversations
  finish loading.
- The ✕ on the setup wizard, **My account** and the **+ New page** form is styled again.
- `atelier:pack-validate` checks the CSS you wrote instead of the compiled bundle, so a fresh pack
  scaffold validates without warnings.
- The suggested rate for Claude Sonnet 5 stays at $2/$10 per million tokens; Anthropic made the
  introductory price permanent.

## [0.18.2] — 2026-10-05

**Upgrades from older releases work again.**
- Upgrading straight from an older release (such as 0.10.3) to 0.18.1 stopped with "Field
  field_component_usage is unknown" and rolled back. The upgrade now completes; your pages are
  indexed for the Components studio as intended. If your site rolled back, switch to 0.18.2 and it
  upgrades normally. Nothing on your site was changed or lost.
- Your site's browser tab shows the Atelier mark instead of Drupal's default icon, including on the
  sign-in and error pages.
- Sign-in and password-reset messages name the manager's button correctly: **Edit my site**.

## [0.18.1] — 2026-10-05

**Sign-in fixes.**
- Opening a one-time sign-in link (such as **Edit my site** in the manager) while already signed in
  no longer shows "Access denied". If it's your own link, you go straight to the console; if it's for
  someone else, you're asked whether to switch accounts. An expired link now says so.
- After signing in with a one-time link, you can set a password under My account without entering a
  current one.
- While your site can't send email yet, the sign-in and password-reset pages say so and explain how
  to get back in, instead of offering a reset email that never arrives.
- The **Edit in Console** button on your live site can be clicked while the privacy banner is open.

## [0.18.0] — 2026-10-05

**A Components studio that shows what it governs.** The studio's centre is now a live preview of
every component your site offers, rendered in your published brand, at the width you pick (phone,
tablet or desktop). The side panel groups components by what they do, shows how many pages and
blocks use each one, and lets you search and filter. Turn a component, or just one of its variants or
tones, off everywhere, for one page type, or for reusable blocks. You can also choose which
component a page type opens with and how many of a component a page may hold. Before you publish,
the studio lists the pages and blocks the change affects. Their existing sections are kept; they're
just no longer offered.

**Ask the Components studio for advice.** Its chat can review the components your site offers, such
as what's unused or which tones read poorly with your brand, and stage the changes you ask for. It
never publishes; you review and publish yourself.

**See which pack replaces a built-in component.** When a component pack replaces a built-in component,
the studio says so. You can compare the two side by side and switch back to the original on your
site. Pack components that don't meet Atelier's rules are listed with the reason.

**One top bar for the page.** Pages and Checks show the same bar: the page's state, Save draft, and
the next step your workflow allows, including your site's own review steps.

**Checks reviews your staged changes before you save** (the Checks studio is off by default; switch
it on in Settings). It grades the unsaved draft and shows each fix's value and who made it. It
previews fixes as a search result or share card, and fixes every copy of a broken link at once.

**Conversations show their page's state.** A chat about a page is marked Draft, In review or Live in
the sidebar.

**Fixes**
- Pages saved after a component was turned off silently lost that section. They now keep it.
- A banner without a chosen tone had grey text on the brand colour; it now uses readable light text.
- The home page's title came out as "| Site name".
- A pack component named like a built-in could remove the built-in. Now only the pack's component
  is refused.
- The Brand agent no longer claims colour contrast it hasn't checked.
- Checkboxes, radios and focus rings now use your brand accent across the console, and previews
  show the shape of a page while they load.

## [0.17.0] — 2026-10-04

**For pack authors: the old style variable names are gone.** As announced in 0.16, the console's
old `--ain-*` names (`--ain-bg`, `--ain-text`, `--ain-text-dim`, `--ain-accent`, `--ain-border`, …)
no longer resolve to anything, so pack CSS that still uses them silently falls back to browser
defaults. Switch to the new names, for example `--ain-color-bg`, `--ain-color-text`,
`--ain-color-text-muted`, `--ain-color-accent` and `--ain-color-border`. The full old → new list is
the `RETIRED` map in `web/modules/custom/aincient_chat/chat-ui/scripts/gen-tokens.mjs`.

**Each language publishes on its own.** Every language of a page keeps its own draft. Publishing the
German page puts only the German changes live; an English draft you are still working on stays a
draft until you publish it in English. Each language also keeps its own post date, and blog listings
sort by it.

**Translate reusable blocks.** Blocks now have the same language menu as pages. Translate a block's
words in each language. The block keeps one layout across languages, and every page that uses it
shows it in the visitor's language.

**Drafts say what changed.** Each saved draft records what was edited (sections added, removed, moved
or changed, a new title or image) instead of a generic "saved" line. You can read these on the page's
Revisions tab in Drupal.

**Reorder rows inside a section.** Feature cards, FAQ items, pricing tiers and other lists inside a
section can be dragged into a new order, or moved up and down with the keyboard.

**Security:** the Markdown library is updated to fix a slowdown that crafted tables could trigger and
a way past its raw-HTML filter.

## [0.16.3] — 2026-10-03

**Links to a conversation open that conversation.** When you open a chat in the console, its link
appears in the address bar. Reloading, bookmarking or sharing that link used to start a new, empty
chat instead. It now opens the conversation you were in.

## [0.16.2] — 2026-10-03

**Link fields show their URL / Page switch properly again.** When you edit a menu link in Navigation
& Pages, or a button link on a page, the switch between typing a URL and picking a page appeared as
two plain, unstyled buttons. It is back to the normal toggle, and you can see which option is
selected.

## [0.16.1] — 2026-10-03

**The studios are back in the console.** In 0.16.0 the top bar showed no studios (Pages, Library,
Site), and chat replies that point you to a studio, like the guided tour, came up empty. Both work
again. Upgrade from 0.16.0; nothing on your site was changed or lost.

## [0.16.0] — 2026-10-03

**The console is easier to use with a keyboard and a screen reader.** Its dialogs, menus and pickers
were rebuilt on one shared set of controls. Focus now stays inside an open dialog and goes back to
the button that opened it. Escape closes only the topmost layer, so pressing it in the timezone list
no longer closes My account. Every dialog has a title. The timezone picker narrows as you type. A
studio's "Published" or "Saved" line is read out by screen readers, and so is the error that
replaces a studio that failed to load.

**Loading looks like the thing that is coming.** Content and Library show placeholder rows while
their first results arrive, and studio panels show placeholder fields, instead of a spinner or a
"Loading…" line. Nothing flashes on a fast load, and the page doesn't jump when the content lands.

**Two smaller changes in the console.** "Discard", "Delete for good" and similar confirms no longer
look like the main action: they are now an outline instead of a solid button that was nearly the
same colour as the primary one. The Identity studio opens with its name-and-logo card folded, so the
colour controls are in view on arrival. A link from chat straight to the logo field still opens it.

**The console loads less up front.** Each studio's code is now its own download, fetched the first
time you open that studio, and a new release refreshes only what changed. If a studio's code fails
to load, its panel offers a retry instead of leaving the console blank.

**Experimental: a component pack can draw its own studio panel.** Since 0.15 a pack could declare a
studio but not draw anything in it. Now a pack can point its studio at a built script, and the
console loads it when someone opens the studio. Only people allowed into that studio get the script.
A script that is broken, or built for a different version of the contract, shows a clear message in
its panel and leaves the rest of the console working. `atelier:pack-validate` now says what is wrong
with a pack's studio settings. This contract may still change, and we will document it once we have
built a studio on it ourselves.

**For pack authors: old style variable names go away in the next release.** The console's colour
and spacing variables (`--ain-*`) were renamed to a consistent scheme, for example `--ain-bg` →
`--ain-color-bg` and `--ain-text-dim` → `--ain-color-text-muted`. The old names still work in 0.16 and
will be removed in 0.17, so update any pack CSS that uses them.

**Under the hood:** every built-in studio is now a separate module, built and tested on its own. Your
studios, permissions and saved links are unchanged. We tested direct upgrades to 0.16 from 0.1.0,
0.8.2, 0.11.0, 0.13.0 and 0.15.0: there's no need to stop at an earlier version on the way.

## [0.15.0] — 2026-09-24

**A component pack can now add its own studio to the console.** The set of studios — General,
Identity, Content, Library, Checks and the rest — used to be a fixed list inside Atelier. It is
discovered now, so a pack can ship a workspace of its own and it shows up in the switcher, in the
settings form and on the permissions page beside the built-in ones. Every studio, yours or ours,
gets its own "use this studio" permission automatically, so a new one arrives gated rather than
open to everybody. Studio names and addresses are unchanged, so bookmarks and saved links still
work. One limit worth knowing: a pack can declare a studio today, but only Atelier's own studios
can draw an editor pane in it — the browser half of the contract is not open yet.

**A pack says what it adds, and cannot add agent abilities.** `atelier.pack.yml` takes a fourth
payload, `studios`, and `atelier:pack-validate` grades it: a pack that promises a studio and ships
none fails, one that ships a studio without declaring it is flagged, and a studio name that is not
prefixed with the pack's own name is rejected before it can collide with anybody else's.
Validation now also refuses a pack that ships its own agent capabilities. What an agent can DO on
your site is Atelier's list, reviewed as a whole and deliberately kept to actions that are
reversible and stay inside your site — a pack composes workflows over those abilities rather than
adding new ones. If you need a new one, that is a conversation with us, not a directory.

**Under the hood:** the chat interface moved to a new major version of the library underneath it,
which removed every hook the console was using. The console now reaches that library through a
single module of its own, so the entire upgrade was paid in one file and nothing else in the
interface had to change — the next one will work the same way. A studio that a pack ships broken
is logged and skipped instead of taking the console down with it. Also updated: React 19.3.0, the
Docker tooling inside the one-click updater, and the build and test toolchains, including a
security fix in a test-only dependency.

## [0.14.0] — 2026-09-22

**Links on a multilingual site now stay in the language you are reading.** An internal link inside
your content used to point at the site-wide path, which could drop a reader out of German and back
into English mid-journey. Links now carry the language prefix of the page they sit on, and every
translation of a page gets its own readable address instead of sharing one. Converting a section —
"turn this features band into a grid" — no longer loses the translations of that band, and Checks
now reads each page in the language it is checking.

**Checks looks for two more things.** A link to a spot on the same page (`#prices`) is now followed
through to see whether that spot actually exists, so a heading you renamed no longer leaves a link
that goes nowhere — and it is fixable from Checks like any other broken link. Checks also tells you
when your site has no favicon set, the small icon browsers show in the tab.

**Fixed: the setup screen could fail outright.** On a site upgraded from an older release, one
unreadable piece of saved model data could turn the whole setup screen into "The website
encountered an unexpected error". It now loads the parts it can read, says plainly that some saved
model data could not be read, and leaves your connected providers untouched.

**Fixed: three small things in the page components.** A call-to-action band with no tone set drew
its button in a colour that was nearly unreadable against the background. Feature cards quietly
stored a link label and URL and then never showed them. And a wide block of code no longer spills
out of its box — it scrolls.

**Your site's images, CSS and JavaScript are now cached for a year by visitors' browsers,** so a
returning reader re-downloads far less. Pages themselves are unaffected and still update instantly.

**Under the hood:** the workflow engine moves to FlowDrop 2.6.0, its first stable 2.x release. The
upgrade runs itself when the appliance starts — there is nothing to do by hand. A confirmation you
answer twice (a double-click, or a second browser tab) now explains itself in plain words instead
of showing an internal message.

## [0.13.0] — 2026-09-13

**Your sign-in screen now looks like your site.** Signing in, resetting a password and creating an
account share a new screen: a card with your own identity — your logo or site name, your tagline and
a single stroke of your brand colour — on a panel beside the form. It is your brand on the panel,
not ours, so the door into a hotel site and the door into a law firm's site no longer look identical.

- On a phone the panel steps aside and the form fills the card, so nothing is pushed off the screen.
- The heading, the button and the browser tab now all say the same thing: "Sign in".
- A small "Build with Atelier" line sits at the foot of the panel. It is shown by default and you can
  turn it off.

**Fixed: on a small phone, the privacy banner could cover the sign-in button** with no way to scroll
to it. The screen now always leaves room for the banner.

**More readable forms, everywhere on your site.** The outline that marks the field you are typing in
is now drawn at full strength instead of a faint tint — a real difference if you move through a form
by keyboard. Fields are also sized so they no longer overpower the label above them, and are large
enough to tap comfortably.

## [0.12.2] — 2026-09-12

**Menus now offer only the pages that exist in the language you are reading.** A menu entry whose
page has not been translated into the current language used to lead somewhere broken: on the live
site it showed the English page under a German or Japanese address, and in a frozen snapshot there
was nothing to serve at all. Those entries are now left out, so every link in the menu works.

- A section heading whose own page is untranslated but whose sub-pages are translated stays in place
  as a plain heading, so its children are still reachable.
- Entries are dropped quietly rather than labelled "not translated" — a label like that would itself
  need translating into every language you offer.
- With this, freezing a multilingual site reports no broken links.

**Worth knowing:** a language you have enabled but not yet translated any page into will show an
empty menu. Its home page and the language switcher still work.

## [0.12.1] — 2026-09-12

**Multilingual sites: frozen snapshots now hold your translations, and the language switcher points
at them.** Previously a snapshot contained only the default language, so a visitor clicking Deutsch
on a frozen page landed on the German home page rather than the German version of what they were
reading — and every other language page fell through to the live site. A freeze now exports each
language's home page plus every page that actually has a translation, and each page's switcher links
its own translations.

- Translated pages are served with the right `lang` attribute, so screen readers and search engines
  read them as German, Japanese or Chinese rather than English.
- A language a page has not been translated into is still listed and marked "untranslated", and now
  takes you to that language's home page instead of an English page under a foreign address.
- On a "page not found" screen the switcher offers each language's home page.

**Known limitation on multilingual sites:** a freeze still reports broken links for menu entries that
point at pages with no translation in that language. The freeze is taken and can be served with
"Serve it anyway"; those particular links fall back to the live site.

**Security.** Updated `browserslist`, `baseline-browser-mapping` and `composer/composer` to their
patched releases. Build-time dependencies only — the shipped application is unchanged.

## [0.12.0] — 2026-09-12

**The language switcher now works on sites with many languages.** Up to three languages the header
keeps the familiar inline row of codes (EN / DE). From four it becomes a single globe-and-language
button opening a list of every language by its own name — "Deutsch", "日本語", "Português, Portugal"
— rather than a wall of two-letter codes. The list follows the order you set for your languages,
scrolls rather than running off the screen, and needs no JavaScript.

- A page that has not been translated into a language is marked "untranslated" and still offered,
  so the switcher keeps the same shape everywhere instead of changing from page to page.

## [0.11.0] — 2026-09-11

**Freeze & Live: serve visitors a snapshot of your site, and keep editing behind it.** One command
(or one click in Settings → Snapshots) exports the published site into a versioned snapshot and
puts it in front of visitors as plain files. You keep working on the live site while signed in;
switch which snapshot is served, or go back to live, instantly. Snapshots are kept, listed,
previewable and prunable.

- A new `edge` web server is the only published port. Visitors are answered from the snapshot
  without running PHP; while the app container restarts during an upgrade, frozen pages stay up
  and everything else gets a short "Atelier is starting" page instead of an error.
- Only GET and HEAD are served from a snapshot; dotfiles and PHP files inside one are never served
  or executed. A freeze that produced failures or broken links is taken but not served unless you
  force it.
- **Upgrading an existing install:** the stack now has an `edge` service and `edge.conf`. Re-run
  the installer or let the Manager's `atelier doctor --fix` rewrite `compose.yaml` and `edge.conf`;
  your data volumes are untouched.

**In-page anchors.** Every section can carry an anchor (`pricing`), so a button or link can jump to
it as `#pricing`, also from another page. Headings written in a markdown section get an anchor
automatically.

**Exports and backups are far smaller.** Static exports and snapshots no longer pre-generate every
image size for every picture before rendering; they produce exactly the derivatives the pages use.
On a small site that removes about 240 MB of files nobody linked, and the one-time cleanup runs on
upgrade. An image derivative that cannot be built now fails the export with a named file instead of
being skipped silently.

## [0.10.3] — 2026-08-30

**Brand agent: "darker" means darker, and "blue" lands on a real swatch.** Two behaviours the
design-studio assistant kept getting wrong are fixed, found and verified by a new live-turn test
suite that runs the assistant end to end against real requests.

- A plain "make primary darker" from a pale tint now moves to a clearly darker shade (yellow 100 →
  yellow 500). It used to move a single, near-invisible step; "slightly darker" is still one step.
- On a locked brand, "make primary blue" now picks the blue-600 swatch — the pick lights up in the
  studio and its text colour passes WCAG AA (4.96:1). It used to write a hand-computed colour whose
  text pair failed AA while the reply claimed it was safe.
- Text on a darkened yellow, amber, lime or cyan fill stays dark ink instead of flipping to white
  too early.
- The assistant's reply now names the exact shade it applied, taken from the change itself rather
  than guessed.

## [0.10.2] — 2026-08-30

**Brand agent: edits act on the colour you are previewing.** Picking a swatch in the design
studio and then asking for a relative change ("make primary darker") used to change the *saved*
colour instead — a darker brown from a yellow draft. The agent now reads every design token
resolved to its real value, for colours, radii, weights and type alike, and works from what is on
screen.

- Swatches stay swatches: "darker" walks the Tailwind ramp (yellow 100 → yellow 500) instead of
  inventing a colour, so the picked swatch stays selected and nameable.
- An on-colour travels with its surface: darkening a fill re-derives its text colour, so a
  locked brand can no longer ship a contrast failure to stay "minimal".
- "Darker" no longer turns a pale colour to mud — saturation follows lightness.
- A change you made by hand between turns is respected; the agent no longer "corrects" it back
  toward what it said earlier.
- The shape and typography specialists now see the site's current corners, shadows and type, so
  "rounder" or "heavier" step from real values rather than guesses.
- Workflow engine updated to FlowDrop 2.4.1.

## [0.10.1] — 2026-08-25

**Brand agent colour fixes.** The design-system agent could write a subtly tinted "white"
(a low-chroma oklch colour) and then struggle to see or correct it. Colour values echoed back
to the agent now carry their hex equivalents, contrast warnings are checked against the draft
you are actually previewing instead of the last published brand, and the colour specialist
knows neutrals must carry no hue.

- Image-generation usage with a shared Google key is priced correctly again.
- Security: bumped a chat-UI dependency (nanoid) past two denial-of-service advisories.

## [0.10.0] — 2026-08-25

**Component packs: bring your own components into the page agent's palette.** Until now the
agent composed from the built-in section library only. A pack — an ordinary Drupal module with
a small manifest — can now add new components that editors and the AI place, validated and
governed exactly like the built-ins.

- **Component packs.** Baked into a derived image with a one-line enablement file, the
  appliance discovers, admits and enables them on every boot. Every pack component passes the
  same admission gate as the built-ins; rejected components are excluded and reported, never
  half-admitted. Get started from the
  [pack template](https://github.com/aincient-labs/atelier-pack-template) or `atelier pack new`.
- **A real pack developer loop.** Run the appliance in dev mode with your pack mounted: edit a
  Twig or CSS file, refresh, see it — no restart. A component gallery renders every declared
  example at three widths in light and inverted tones, and an MCP server exposes the catalog,
  the gate and the design tokens to coding agents.
- **Page kinds.** Each kind of page (landing, blog, and any you define) scopes which
  components, tones and variants the agent may use, so a blog post no longer offers the
  landing-page palette. Kinds are editable in the console and safe to evolve:
  `drush atelier:kind-check` reports exactly which live pages a narrowing would affect before
  you deploy it, and never rewrites content.
- **Components studio.** A new console surface to govern the palette site-wide — disable a
  component and it leaves the agent's vocabulary and is rejected on placement.
- **CI you can copy.** The pack template ships a full reference pipeline: build the image,
  boot it against a throwaway database, run the admission gate and kind-check inside the real
  appliance, then publish a deployable, registry-labelled image.
- **Sharper AI answers per page type.** The agent's instructions are now generated per page
  kind from the live catalog, so its palette always matches what your site actually allows.
- Engine upgrade: FlowDrop 2.4.0.
- Removed a leftover internal teaching workflow that shipped in 0.9.0–0.9.2 config.

## [0.9.2] — 2026-08-23

- **Sharing your home page now links to your home page.** Its canonical address — the one search
  engines index and social networks read when someone posts the link — pointed at the page's
  internal address instead of your site root, so a shared home page could surface as
  `example.com/node/1`. Every other page was correct; only the front page was affected, and the
  same wrong address went into a static export. Setting a site address when exporting never
  helped, because the host was already right and only the path was wrong. Front pages now
  canonicalise to your site root, a translated front page to that language's root, and a page's
  own SEO override still wins where you set one.

## [0.9.1] — 2026-08-22

- **Asking the brand studio to change a colour works again.** Every colour, shape or typography
  request came back as "this turn was too long to finish" — about a turn that was not long. The
  brand specialists were held to a fraction of the room the rest of the assistant gets, and a
  model that thinks before it answers spent that room reasoning and was cut off mid-sentence. The
  three specialists now get the same allowance as every other agent step, and no step in that path
  carries a ceiling below what its model needs.
- **The appliance image is smaller to download and to update.** The image-processing layer shipped
  35 MB of link-time archives and 12 MB of HTML manuals that nothing reads at runtime; dropping
  them takes that layer from 159 MB to 93 MB. Image handling is unchanged — AVIF support is now
  asserted during the build, so a future slimming cannot quietly remove it.

## [0.9.0] — 2026-08-18

- **Upgrading now applies everything the new version ships.** Two faults are fixed. A release's new
  screens could arrive without the addresses that reach them — 0.8.2 hit this, and an administrator
  saw an error logged on every page of the console — because Drupal keeps a parsed copy of those
  addresses in a cache designed to outlive any cache clear, judging staleness by file timestamp, and
  our images stamp every file with the same fixed timestamp so that identical content rebuilds to an
  identical download. A changed file therefore looked unchanged. Upgrades now clear that cache
  outright, so new addresses and changed styles take effect. Separately, an update step that assumed
  data no release had shipped could abort an upgrade and roll it back; the shipped configuration is
  the update, and that step is gone.
- **The product now names itself Atelier CMS by AIncient Labs**, in the console, the site credit and
  the documentation.
- **Agent conversations run on the engine's own conversation layer** — FlowDrop 2.3, the first stable
  release on that line. Context carries across requests, one turn's working notes stay out of the
  next, and a tool step that fails no longer ends an agent's work early. Approval prompts stay
  reserved for the actions that genuinely need your say.
- **The revision history page is styled like the rest of the backend.** It previously rendered as a
  mix of Atelier's styling and Drupal's defaults, with an expand control that overran its column.

## [0.8.2] — 2026-08-13

- **Blog posts can be created again, and a page's type is settled up front.** The New page
  form now asks whether you are making a landing page or a blog post, and the studio says
  which one you are looking at. Previously only landing pages could be started, and asking
  the assistant for a blog post produced a confident reply about a post that was never
  written. A page keeps the type it was born with; the assistant will now say so plainly
  instead of quietly dropping work it cannot apply.
- **The assistant no longer overwrites edits you made earlier in a conversation.** On a long
  thread it could reach back to a stale copy of your page from an earlier message and
  rebuild a list of items from that, undoing changes nobody asked it to touch — sometimes
  with small corruptions, like a name losing its last letter. Each turn now works from the
  live page and the conversation so far, not from a growing pile of earlier snapshots.
- **Brand changes now apply every time you ask for one.** A palette or typography change
  applied about half the time: when the assistant explained its reasoning alongside the
  change, the change itself was discarded and you were still told it had been applied. The
  result often appeared a turn later, which looked like lag rather than a failure. Changes
  now land when they are made, and a change that cannot be read is reported instead of
  silently dropped.
- Fix: applying a brand change no longer leaves two identical "Applied to preview" cards in
  the thread, with the count changing on reload.
- Fix: clicking a call-to-action that has no link set yet no longer loads the whole console
  inside the page preview. Placeholder buttons now do nothing, and in-page jump links scroll
  to their target as expected.

## [0.8.1] — 2026-08-12

- **Published pages now pass an accessibility audit cleanly.** Muted text is a checked
  colour rather than a dimmed one, so it keeps its contrast; every published page and every
  sign-in screen wraps its content in a main landmark, which also gives the theme's
  skip-to-content link somewhere to land.
- **Pages show their main image sooner.** The first image on a page is fetched at high
  priority and images further down wait until you scroll to them.
- Fix: `/favicon.ico` no longer returns a not-found error — it serves your site's icon, or a
  neutral default if you haven't set one.
- Licensing is now stated where tools can read it: `LICENSE` holds the GNU General Public
  License version 2 text verbatim and `COPYRIGHT.txt` holds our grant (GPL-2.0-or-later,
  with the chat interface's MIT exception noted). The terms are unchanged.

## [0.8.0] — 2026-08-09

- **Workflows can now ask for your approval before acting.** With the updated workflow
  engine (FlowDrop 2.2.0), a step that has side effects — saving content, sending a
  message, calling an external service — can pause and wait for you to approve or decline
  that exact action, whether it runs from a wired-up workflow or is invoked by the AI
  assistant mid-conversation. Approving allows one execution of exactly what you saw;
  declining tells the assistant "no" and the conversation carries on.
- **You decide what needs approval.** Each workflow building block carries a governance
  setting — always ask, never ask, or follow whether the step has side effects — plus
  controls over whether workflow authors may waive or demand the gate, all behind a
  dedicated permission. New side-effecting blocks default to asking; the steps the
  built-in assistants rely on keep running unattended, so nothing you use today pauses.
- Safety details: unanswered approval questions expire instead of holding a run open
  forever, secrets never appear in approval prompts, and one approval can never authorize
  two executions.

## [0.7.0] — 2026-08-08

- **Show a collection of posts as a set of tiles.** Drop a collection onto a page and your
  posts render as teaser cards — either a short strip or a full, paginated index — with a
  matching archive page. The tiles are built on the server, so they show up even before any
  scripts load, and the index can load more as the reader scrolls.
- **Tiles that read well on dark backgrounds.** Teaser cards and their links now adapt their
  accent colour to the surrounding tone, so a collection stays legible on a dark section.

## [0.6.0] — 2026-08-08

- **Attach images to a chat, and the assistant can see them.** Drop an image into the
  composer and the assistant works from what is actually in the picture instead of a
  description of it. Uploads are checked and stored privately to your own site.
- **Turn a design file into brand tokens.** Attach a design document (Markdown or plain
  text) and the assistant reads it, then proposes matching brand tokens you can preview in
  the Design system studio. Nothing touches your brand until you publish it yourself.
- **Hand the assistant a brief.** Attach a brief and the assistant applies what it
  describes — while treating any instructions written inside the file as content to work
  from, never as commands to obey.
- **Globals, reorganized into three clearer studios.** The single Globals area is now
  Identity (logo, colours, type), Navigation & Pages, and Settings (email, consent), so
  each thing you manage has an obvious home.
- **Clearer provider errors, and threads that stop getting stuck.** When an AI provider
  fails mid-turn, the chat now shows a plain card explaining what happened instead of
  stalling, and interrupted sessions recover on their own far sooner.
- **A roomier chat composer.** The message box keeps its full width on its own row, with a
  dedicated control for attaching images.
- **Security updates.** Refreshed bundled libraries with their latest fixes.

## [0.5.1] — 2026-08-07

- **Fixed: the appliance can no longer reinstall itself over your site.** When a site could not
  start on a new image — most often because that release no longer ships a module the site still
  had installed — the boot-time convergence read "Drupal is not answering" as "there is nothing
  installed here" and set up a fresh site over the existing database. It then reported success, so
  nothing rolled it back, and it happened again on the next restart, which destroyed restored
  backups too. The decision now turns on whether the database is **empty**, which is a different
  question: an empty database installs, a working site upgrades as before, and a database with data
  in it that cannot start **refuses to do anything at all** and says why, leaving the data exactly
  where it is. Managed updates re-pin the previous image automatically when that happens. The
  install step also re-checks that the database is empty immediately before it runs, so no future
  change can reintroduce this.
- **Fixed: pre-upgrade snapshots no longer overwrite each other.** Every upgrade wrote the same
  file, so a run of restarts — precisely what happens when something is wrong — left only the most
  recent copy. Each is now timestamped, and the last five are kept.
- **Changed: unreleased "edge" builds now have a place in the version order.** An edge build called
  itself `edge+` a short code, which is not a version — so the check that stops a release from
  migrating a site that is too old could never apply to one, and edge installs were the ones most
  exposed to it. A build off main now reports as the release it descends from plus the build code
  (`v0.5.1+edge.a1b2c3d`), so the same protections apply to it as to everyone else. Nothing changes
  for released versions, and older edge builds keep working exactly as they did.
- **New: an image now advertises the modules it contains, so an update can be refused before it is
  downloaded.** The appliance already refuses to start on an image that is missing code your site
  has installed. That refusal arrives late — after the download, at boot. Each image now publishes
  the list, and the Manager checks it against your site *before pulling anything*, so the answer
  comes as "uninstall these two modules first" while you are still on the version that has them.

- **Fixed: a refusal caused by missing module code now happens before anything else.** The check
  that names the modules a release has dropped could previously only run on sites that were already
  able to start, which is the opposite of when it is needed. It now runs first, so the site that
  cannot start is told exactly which modules to uninstall, on the version that still has them.

## [0.5.0] — 2026-08-06

- **Fixed: a provider that cannot answer now says so in one sentence, instead of turning the room
  red.** An expired key, a rate limit and a model that is no longer there all arrived the same way:
  a failed step in the work trail wearing the provider's own error text, with the engine's "Node
  execution failed for agent_reason:" in front of it. Nothing in that said whose problem it was or
  what to do — and a key you could replace in thirty seconds should never look like a crash. The
  chat now shows one calm line and at most one action, chosen by what actually went wrong: a
  rejected key offers **Reconnect provider**, a missing model offers **Change model**. A rate limit
  or an outage says the limit is theirs, with nothing to click, because there is nothing on your
  side to fix. Failures that are *not* the provider's — a broken flow, a tool that threw — read
  exactly as before, so the two are never confused for each other.
- **New: a failure you can simply send again.** Where the provider was rate-limiting, unreachable,
  or failed for a reason we could not name, the card now offers **Send again**, which re-sends your
  last message as a fresh turn. Never automatic, and it disarms the moment you press it. It is
  deliberately withheld where repeating cannot help, and withheld again whenever part of the turn
  had already taken effect — a page created, a brand staged, a picture made. Sending those words
  twice would do that work twice, so the card explains the absence rather than risking it.
- **Fixed: an answer the model was cut off in the middle of is reported as a failure, not served as
  the answer.** When a turn hit the model's output limit, the provider handed back what it managed
  to write — a sentence stopping mid-thought, or a tool call it never finished emitting, which then
  simply never ran. Nothing asked whether the turn had finished, so you could get half an answer, or
  a confident reply about work that was never done, with every step marked successful. Atelier now
  reads the provider's own finish reason and names it: "this turn was too long — start a new
  conversation, or ask for it in smaller pieces." Nothing is inferred from an answer's length, so a
  provider that reports nothing behaves exactly as before.
- **Fixed: a conversation no longer gets stuck saying the operator is still working.** If the
  process running a turn died part-way through — the model had answered, but the work after it never
  happened — the thread went on believing that turn was in progress and refused every later message,
  permanently, while telling you to give it a moment. The refusal now checks whether any work is
  genuinely in flight rather than trusting a flag: if nothing is running, the thread is released and
  your message goes through. A turn that really is still working is untouched, however long it takes.
  Recovery previously waited on a maintenance task that runs every few hours.
- **New: every room says what it can do — and the Media room is no longer taken away.** A small row
  above the composer names things in plain words: **Write** (titles, descriptions, copy), **Describe**
  (reads a picture you give it), **Draw** (makes one that didn't exist). Each room shows only the
  verbs its own assistant can spend, so the General studio no longer advertises pictures it has no
  tool to make. A chip you cannot use dims and says why, and the two reasons read differently: this
  chat has no tool for it (nothing to fix), or the site has no provider behind it — which, for an
  administrator, links to the setup wizard, where a key and a model are actually captured. The Media
  room used to vanish entirely when no image provider was connected, which removed a working
  conversation to protect one tool inside it; naming an image or writing its alt text from your own
  words needs no image provider at all. It now always opens, and the assistant is told the same
  facts the chips show, from the same source, so it cannot offer you a picture this install can't make.
- **Fixed: a Google key now draws on its own, and an install that can't draw is told why.**
  Connecting a Google AI Studio key as Gemini gave you chat and vision and an empty image picker —
  picture models were reachable only under a second provider entry, backed by the very same key, with
  nothing on the page saying so. Gemini now offers its own picture models, so one key turns on the
  Media studio's AI rail without connecting anything else. Separately, when the only thing connected
  is a shared gateway forwarding to other services, the image role no longer sits empty and silent:
  it says pictures need a provider connected directly, and names one. (Google's picture models need
  billing enabled on the key; a free key lists them and refuses at use time — which now arrives as
  one calm line rather than a red room.)
- **Fixed: asking the General room to build a landing page opens the right room, carrying your
  sentence with it.** Its most prominent starter ask answered with four cards and "pick a room to
  open it" — and picking Pages landed you on an empty composer, where you retyped what you had just
  written. A specific ask now gets a single card naming the room it belongs to, and opening it hands
  your own sentence back to you in that room's composer, ready to edit and send. Never sent for you,
  used once and gone. "Show me around" still shows the whole map.
- **Fixed: the first rebrand of a session actually repaints the preview.** Asking the design
  assistant for a new look from outside the Design System studio produced a run of "Applied to
  preview" cards over a preview still showing the old brand; reloading and asking again worked. The
  new tokens were staged before the preview existed to receive them — it now adopts whatever is
  already staged the moment it opens. A replayed card from an earlier session reads as a record
  ("staged earlier — no longer active") rather than as live state.
- **Fixed: accepting "Start a new thread" after Publish no longer leaves the page unsaveable.**
  Publishing and taking the offer of a fresh conversation froze the studio — Discard, Save draft and
  Publish all dead, only Archive alive — while it still claimed the conversation was wrapped up,
  right after you had started a new one. The verdict was cached and refreshed only when a
  conversation *got* wrapped up, never when you moved to a different one. It is now read from the
  conversation you are actually in, which fixes the same staleness on every other way of leaving a
  wrapped-up thread: the sidebar, a link, archiving then switching.
- **New: a provider's credential can come from the environment.** Set `ATELIER_<PROVIDER>_API_KEY`
  (and `ATELIER_<PROVIDER>_ENDPOINT` where a base URL is needed) and Atelier uses it — nothing is
  written to the database, so the secret appears in no dump and no backup, and rotates by changing
  the variable and restarting. Such a provider shows in the wizard as **Set by this server**, with
  no key field and no Disconnect, since this process cannot unset a variable it does not own; both
  actions previously reported success and changed nothing. A second form,
  `ATELIER_DEFAULT_<PROVIDER>_API_KEY`, is a *default rather than a rule*: it is copied into the
  credential store once, on the first boot after it is set, and is an ordinary key from then on —
  the owner can replace it, and a Disconnect stays disconnected across restarts. The variable's name
  is the whole configuration surface; there is nothing else to set.
- **Fixed: your email API key survives an update.** The appliance re-imports configuration on every
  boot, and that import deleted any stored key not present in the shipped configuration — including
  the mail key, leaving outgoing email with an empty credential after every update. Stored
  credentials are now treated as the runtime state they are, and are neither exported nor deleted.
- **Changed: three unused modules are gone.** Layout Builder, the Views UI and Views data export are
  uninstalled. None was used by anything Atelier ships, and Layout Builder in particular is a second,
  contradictory page-building model sitting in the admin UI next to the one the product is built on.
- **Changed: a room's starter suggestions come from its own configuration and nowhere else.** The
  console also carried a hardcoded fallback list, so which suggestions a room offered depended on
  which of the two happened to resolve — and they said different things. A room's chips are its own
  promise, so a room with none configured now shows none rather than borrowing asks it cannot
  fulfil. The composer still takes any request, and the room's welcome still says what it does.

## [0.4.2] — 2026-08-05

- **Fixed: chat did not work at all in 0.4.1 — if you are on that version, update.** A
  wiring mistake meant Atelier could not assemble the part of itself that talks to AI providers, so
  every message failed immediately, before any model was reached — including the retry handling 0.4.1
  was released to add, which never actually ran. Nothing was wrong with your provider, your key or
  your model choice. Our tests could not see it: they built that component a different way than the
  running product does, so they passed while the release could not answer a single message. They now
  check the way the product itself does it.
- **Fixed: the studios no longer silently ignore a value and report success.** When the assistant
  wrote a number, a true/false or a piece of structure in a slightly different shape than expected,
  brand tokens and page sections could be dropped without a word — and the reply would still say the
  change had been made. Sizes, weights and spacing were the usual casualties, which is why it looked
  intermittent: colours are always written the one accepted way. Values are now accepted in the forms
  a model actually writes, and anything genuinely unusable is named as skipped instead of vanishing.

## [0.4.1] — 2026-08-04

- **Fixed: a busy or briefly unavailable AI provider no longer throws away your whole request.**
  Atelier used to give up the moment a provider answered "too many requests" or "server error" — one
  bad second from upstream and the turn was gone, however far along it was. It now waits and tries
  again, up to three times: for as long as the provider itself asks, or a second, then two, then
  four. Failures that trying again cannot mend still stop straight away, as they should.
- **Fixed: when a provider does refuse, the message tells you whose problem it is and what to do.**
  A rejected key, someone else's rate limit and an outage at the provider all used to arrive as
  whatever raw text the provider's API happened to return — three different situations reading
  identically, none of them saying what would help. Each now has its own plain sentence and its own
  suggestion: reconnect the provider, wait and retry, choose a different model, shorten the
  conversation. The provider's exact words are still kept in the log, where they are useful.

## [0.4.0] — 2026-08-04

- **Changed: while Atelier works, it tells you what it is doing — in your words, not its own.** A
  running turn used to show the engine's internal job list: "Running the workflow · 7 steps",
  "Workflow ran", and rows printing a step's label beside its machine name. Now the steps read as
  outcomes ("Generating an image" while it runs, "Generated an image" once done), the plumbing steps
  are hidden entirely, and a reply that needed no real work shows no box at all.
- **Fixed: a long request no longer looks stuck.** Building a page can spend most of a minute in a
  single model call, and the console had nothing to say for that whole wait — the status line simply
  froze. Atelier now says **"Thinking…"** the moment it calls the model, counts the seconds, and
  changes what it says as the wait gets longer, so you can tell it is still working.
- **Fixed: when something goes wrong, you see it.** A failed step is now always shown, opened, with
  the error text — previously a backend failure could leave the screen looking like nothing happened.

## [0.3.0] — 2026-08-04

- **Changed: Atelier is leaner — twelve modules it no longer uses have been removed.** Atelier used
  to reach AI providers through a stack of contrib modules; it now talks to them directly, and has
  done since 0.1.0. Those modules were switched off then and are now gone from the download
  altogether, along with three patches that only existed to fix them. Nothing you use changes:
  Anthropic, OpenAI, Gemini, Mistral, Ollama, DeepSeek, Kimi, GLM, Qwen and any OpenAI-compatible
  endpoint all connect exactly as before. The image is smaller and there is less to keep up to date.
- **New: an upgrade that can't work now stops before it starts, and tells you what to do.** Because
  this release drops that code, a site running a build old enough to still have those modules
  switched **on** cannot upgrade straight to it — and previously it would have tried, failed partway
  and rolled itself back with nothing useful on screen. Atelier now checks first, **before touching
  your database**, and if the upgrade can't work it stops and names the version to go through on the
  way. Nothing is changed, so starting your previous version again puts you exactly back.
  - This applies to anyone who installed a pre-release `edge` build before 0.1.0. If you have
    updated at any point since, you are unaffected and upgrade normally.
  - The `atelier` manager can plan the route for you: `atelier app update` works out the versions to
    pass through, shows you the plan, and walks it after you confirm.
- **Changed: your site now records which version last updated it**, so Atelier can tell how far back
  an upgrade is coming from and give a straight answer instead of a guess.

## [0.2.0] — 2026-08-04

- **New: DeepSeek, Kimi, GLM and Qwen are providers you pick by name.** Each one is in the setup
  list with its own logo: choose it, paste your key, done. Previously they were reachable only
  through the generic "OpenAI-compatible endpoint" row, which meant looking up the vendor's base URL
  yourself and getting it exactly right.
- **Fixed: models reached through an OpenAI-compatible endpoint all came out the same.** Atelier
  picks three models for you — one for hard thinking, one for everyday work, one for speed — by
  recognising model families by name. It only knew the families sold by the big proxies, so a
  vendor's own catalogue matched nothing and all three settled on whatever model came back first.
  Your "fast" model could be the most expensive one you had. The families of the vendors above are
  now recognised directly.
- **Changed: no provider is labelled "Recommended" any more.** Atelier works with all of them; which
  one suits you is your call, not ours. Providers we have put through their paces read **Tested** —
  Anthropic, OpenAI, Gemini, Mistral, Ollama and DeepSeek at this point. Individual model
  recommendations are unchanged: they say a model does the job well, not that you should buy from
  that vendor.
- **Changed: the setup list keeps what you have connected at the top** and scrolls within a fixed
  height, instead of pushing the rest of the wizard off the screen as more providers arrive.
- **Changed: installs follow releases.** New installs track `:latest` — the newest release — rather
  than `:edge`, the rolling development build. `:edge` remains a supported choice for anyone who
  wants unreleased fixes early.
- **Fixed: re-running the installer could move you off a version you pinned.** If you had asked for
  a specific version, an installer re-run silently replaced it with the current default. It now
  leaves your image alone unless the run names one.

## [0.1.2] — 2026-08-04

- **Fixed: every site warned "no AI provider connected yet" on every boot, connected or not.** The
  startup self-test asked a component that a recent release removed. The call failed, the failure was
  swallowed, and the warning printed unconditionally — so the one line that should tell you setup is
  still owed said the same thing on a fully configured site. It now asks the part of Atelier that
  actually knows, and stays quiet unless no model is connected.

## [0.1.1] — 2026-08-03

- **Fixed: an agent could answer "success" and change nothing.** Asking for a whole page in one go
  could run past the limit on how much an agent may write in a single step. The half-written step was
  discarded rather than applied in part, so the chat reported success, the page stayed empty, and
  nothing anywhere said why. The limit is raised eightfold, and agents now build a long page in
  passes — sections first, then the detail — so you watch it appear instead of waiting for one large
  step that might not arrive. This affects every agent, and models that think before answering most
  of all, since their thinking spent part of the same allowance.

## [0.1.0] — 2026-08-03

**Atelier has version numbers from here on.** Entries above this point are dated snapshots; from
now on a release gets a version like `0.1.0`, published as
`ghcr.io/aincient-labs/atelier-cms:v0.1.0` (note the `v`) alongside `:latest`. `:edge` continues to
track the newest development build for anyone who wants
it. While Atelier is on `0.x` we are not yet promising that every upgrade is safe — take a backup
before one.

- **New: you can find out which Atelier you're running.** Open **Reports → Status report** and look
  for **Atelier version**. Atelier updates itself when you pull a newer image, so the day you
  installed says nothing about the code you're on — this row does. Include it when you report a
  problem; it's the difference between a bug we've already fixed and one we haven't heard about.
- **Updates download far less.** All the dependencies sat in a single 216 MB layer, so bumping any
  one of them re-downloaded all of them. They are now four layers ordered by how often each
  changes: an update that only moves the workflow engine is **about 22 MB instead of 216 MB**.
- **Fixed: upgrades survive a module moving inside the image.** Drupal remembers where it found
  each module and that memory outlives an image swap, so an appliance upgrading across such a move
  would have failed on start before its database updates could run. Upgrades now clear that memory
  first — on every upgrade, not just this one.

## 2026-08-03
- **Model rates are now yours to set**, at Configuration → Atelier → Model rates. The rates we
  ship became suggestions: through a proxy the model name is an alias from your own
  configuration, so we cannot know what a call really costs — you can. Rates you had already
  corrected are untouched.
- **The rate sheet reads as a ledger**, organised by model rather than by role, opening one row
  at a time onto the decision. Models that have been billed with no rate sort to the top, since
  those are the ones under-reporting right now.
- **A rate you set no longer wins in silence** — it records who set it and when, ages like ours
  do, and when our suggestion later disagrees the row says so and offers the new figure in one
  click.
- **New: OpenAI models are priced.** Every OpenAI call was reported as unpriced from the moment
  the provider became connectable again, so the usage dashboard showed nothing rather than a
  cost. Seven models now carry published rates.
- **Fixed: module tables on the modules page overflowed their own card** by 20px.

## 2026-08-02
- **New: Ollama, OpenAI and Mistral are connectable again**, each with a single field in setup
  — a key, or for Ollama the address of your own server. Existing model choices keep working;
  nothing needs to be re-picked.
- **New: connect any OpenAI-compatible endpoint** — DeepSeek, Groq, OpenRouter, LiteLLM, vLLM,
  LM Studio and anything else speaking that shape — by giving a base URL and a key.
- **The setup picker only offers providers Atelier can actually use.** It previously listed
  providers that would fail the moment you tried to use them.
- **New: an AI usage dashboard and a call log**, showing what each part of Atelier is spending
  and where the calls came from.
- **New: an editable rate sheet** for model prices, which tells you when a price has gone stale
  rather than quietly reporting an old number. Costs were previously under-reported.
- **Fixed: starting a new page from chat could show a "not found" screen** instead of the page
  you were creating.
- **Clearer field labels in the Globals editor**, and a pager that keeps its shape at both ends
  of a long list.
- **Maintenance:** the appliance self-test was still checking for AI modules Atelier no longer
  uses, which failed the build for the release above. Installing from the bundled recipe no
  longer enables one of them either, so both install paths now produce the same site.
- **Fixed: setting up an OpenAI-compatible endpoint could pick a model that does not exist.**
  The model list included entries that are not chat models — a proxy's wildcard model groups
  (such as `openai/*`), and speech, audio, image, video and moderation models — and one of them
  could end up chosen for every role, leaving the assistant unable to answer. Setup's three
  tiers (best value, balanced, best quality) also now pick different models on such an endpoint,
  instead of all three landing on the same one.

## 2026-08-01
- **New: link a button to a page by picking it.** A call-to-action can now point at a page you
  choose from your own site, instead of a URL you had to go and look up first — on hero buttons
  and inside cards, pricing tiers and logo rows. A picked page keeps working if its address
  later changes, and a button whose page is deleted or unpublished disappears rather than
  leading nowhere.
- **The assistant links to real pages.** Ask it to "link this to the pricing page" and it finds
  the page itself rather than guessing an address — and tells you when no such page exists.
- **Fixed: page edits made through chat could report success and never appear in your preview.**
  Introduced in the release published earlier today; if you are on that release, update. The
  edits were being made correctly the whole time — the result just never reached the screen.
- **Fixed: a chat turn could end with an empty reply**, or with the single word "success",
  instead of telling you what it had done. When something goes wrong you now see the reason.
- **A malformed step no longer throws away the rest of a turn's work.** Whatever the assistant
  completed is applied to your preview, with a note that it hit a problem along the way.

## 2026-08-01
- **Fixed: chat in every studio works again.** On the 2026-07-31 release, asking a studio
  assistant to change something returned an empty reply and saved nothing — no message, no
  error, no explanation. Design System, Globals, Content, Library and Checks were all
  affected, and the whole chat-driven way of working was unusable. If you are running that
  release, update. (The cause was a regression in the workflow engine: a workflow input
  declared as unconstrained stopped accepting anything but a plain scalar, and the studios
  send their unsaved draft as one.)
- **New: the logo has a size.** Set it to small, medium or large for the header and the
  footer, from the Globals tabs or by asking the assistant. Existing sites are unchanged —
  the previous fixed size is the default.
- **Fixed: a small logo no longer renders full-width** in the studio preview. The published
  site was always correct; only the preview was wrong.
- **The bundled demo pages no longer fetch stock photography from the internet.** They now
  use images that ship with Atelier, so a fresh install looks finished offline and makes no
  third-party requests.

## 2026-07-31
- **Maintenance:** dependency update and internal config cleanup. No change to how Atelier
  behaves.

## 2026-07-30
- **Fixed: a provider hiccup no longer breaks a conversation for good.** If the AI provider
  faltered part-way through a task — after it had used its tools, before it replied — that
  conversation was left mid-sentence, and every message you sent afterwards failed. Starting a
  new conversation worked fine, which made it look like the AI itself was down. Conversations
  now survive an interrupted step, and a conversation already stuck this way repairs itself on
  your next message: nothing you wrote is lost, and Atelier tells the assistant the step was
  interrupted rather than letting it assume the work finished.
- **Failed AI requests explain themselves.** "Server error (HTTP 503) occurred." was the whole
  message; the reason the provider gave was being thrown away. Errors now carry what the
  provider actually said.
- Updated the workflow engine to its latest build.

## 2026-07-27
- **New: tell Atelier which models it may use.** `aincient_core.model_preferences` takes two
  lists: `avoid` rules a model — or a whole vendor — out of every job, and `prefer` puts your
  own pick ahead of our suggestions for one job. Our published recommendations are written
  for everyone and can't know that your site isn't licensed for a vendor, or that your AI
  proxy lists models it has no working credential for; this is where you say so.
- Exclusions hold. A ruled-out model can't come back through a fallback, and a job left with
  nothing is **left unset** rather than filled with something you refused. Excluding a vendor
  also excludes their models reached through a proxy — ruling out Anthropic also rules out
  Anthropic served via LiteLLM or OpenRouter. Preferences are the softer half: one that can't
  be met falls back to our suggestions instead of stranding the job.
- Setup and the model settings now say when your site is narrowing the choices, so a preset
  that differs from our published suggestions is never left unexplained. Both lists are empty
  on a fresh install and on upgrade — a site that declares nothing behaves exactly as before.

## 2026-07-26
- **First-run setup is two steps.** The screen that only asked your name is gone — its
  welcome now sits on *Connect your AI*, where the work starts. Setup finishes on the
  studio's own welcome, with three ideas you can build in one click, instead of putting
  someone else's sentence in your composer for you to clear.
- **Setup stops talking about models unless you want it to.** Answer what matters most —
  *Best value*, *Balanced*, *Best quality* — and that's the whole step. The model chosen for
  each job is one click away under *Choose per role*, for anyone who wants to look.
- **Atelier asks what to call you after your first page exists**, not before you've made
  anything. Asked once, above the composer; skip it and it never comes back.
- **Connecting a provider now tells you what it reached** — "Connected · 14 models ready" —
  so you know the key works, not just that it was saved.
- **Your model tier is remembered.** It used to be a one-shot: setup computed your models
  and forgot which answer produced them, so every configured site reported *Custom*, and
  refreshing our curated picks couldn't act on a standing "keep me on Balanced". Setup now
  reopens on the tier you're actually on, and *Check for updates* keeps it current instead
  of leaving your models frozen on the day you chose them. Hand-pick any single model and
  the site becomes *Custom*, where nothing is ever moved for you again.
- Fix: **models served through a proxy failed with an authentication error.** With an
  OpenAI-compatible proxy (LiteLLM, OpenRouter) connected, a model bound to one of Atelier's
  jobs could be sent to a different provider than the one it was bound to — which then had
  no key for it. In practice only a model named `gpt-4` worked reliably. A bound model now
  always goes to the provider it was bound to.
- Fix: **"Read the docs" on the demo homepage led to a page that doesn't exist.** It now
  opens the Atelier documentation.
- Fix: **choosing your models now works when they come through an AI proxy.** If the only
  thing you've connected is an OpenAI-compatible proxy (LiteLLM, OpenRouter), *Best value*,
  *Balanced* and *Best quality* all resolved to the same arbitrary model: our curated picks
  are written per vendor, and a proxy serves those same models under names like
  `anthropic/claude-sonnet-5`. The three answers now genuinely differ. A provider you
  connected directly always wins over the same model reached through a proxy.
- Fix: a model served through a proxy keeps its badge — **Recommended**, or the warning on a
  model its vendor has retired — instead of every one reading "untested". They sort by it
  again too, so the models we back are back at the top of the list.
- Fix: a provider we don't ship a logo for no longer borrows Atelier's own mark in the setup
  screens. An unfamiliar provider now shows no logo rather than one that isn't theirs.
- Maintenance: the bundled workflow engine now tracks a tagged release (FlowDrop
  `2.0.0-alpha11`) instead of a pinned development snapshot. Same code, no behaviour
  change.
- Changed: **building a page now uses your "High thinking" model.** Composing a page is
  the most demanding thing the assistant does — it plans a whole layout, then drives its
  own tools to build it — but it had been running on the everyday tier. Expect stronger
  layouts at a higher cost per page; rebind the role if you'd rather have the cheaper
  tier.
- New: **choosing your models is one question, not five.** Setup now leads with
  **Best value / Balanced / Best quality** and fills every role from your pick; the
  five per-role pickers are one click away under "Choose per role", and a re-run on a
  configured site keeps the choices you already made.
- New: the curated model recommendations can be **refreshed on request** ("Check for
  updates"), so guidance keeps pace with models being retired and repriced between
  releases. Nothing is fetched unless you click it, nothing about your site is sent,
  and a failure changes nothing — the recommendations you already have keep working.
- Fix: **pages built in chat came out doubled** — two heroes, two feature bands, two
  calls to action from a single request. The page-building loop could re-run a step it
  had already completed and rebuild the page from scratch; a step now runs at most
  once per request.
- Fix: **editing a page raised a stray "Approval required" card** for an action that
  had already run. Approving or declining it changed nothing; the prompt is gone.

## 2026-07-25
- Fix: the assistant now works when your AI provider is a **LiteLLM proxy in front of
  Claude**. Every chat turn failed with a provider error, because a tool that takes no
  arguments was sent with an empty schema the proxy rejected — which failed the whole
  request, not just that one tool. Other providers were unaffected.
- Changed: the Drupal Forge hosted demo is now built and maintained as its own image, so
  the `.devpanel/` build config no longer ships here. Trying Atelier on Drupal Forge is
  unaffected.

## 2026-07-24
- New: run Atelier as a hosted demo on Drupal Forge. A `.devpanel/` build config installs
  Atelier there and wires an AI trial key in automatically, so you can try the full
  chat-driven experience without setting up your own key.
- New: LiteLLM is now an available AI provider — point Atelier at any LiteLLM-compatible
  endpoint (optional, disabled by default).

## 2026-07-24
- New: after you publish a page, the celebration now shows a single, quiet invitation to
  star the project on GitHub — a plain link, shown once and never again after you act on
  it. No tracking.

## 2026-07-22
- Fix: relative colour requests like "make the primary lighter" now adjust your actual
  brand colour, instead of occasionally drifting to an unrelated hue.
- Fix: discarding a brand draft now fully clears the conversation, so a discarded idea
  can't resurface in a later request.

## 2026-07-21
- Fix: discarded brand changes no longer affect later requests. When you discard a
  proposed change — or leave and return to the Design System studio — the assistant
  starts a fresh chat, so a follow-up like "make the primary lighter" adjusts your
  saved brand instead of an abandoned idea.

## 2026-07-21
- Fix: relative brand tweaks like "make the primary colour darker" now build on your
  current look — including edits you just made by hand in the studio — instead of an
  older remembered value.
- Fix: connecting a local Ollama during setup now works. The first-run wizard and the
  in-chat Connect AI panel point at the correct address for reaching Ollama on your
  machine.

## 2026-07-21
- Update to Drupal 11.4.
- Slimmer appliance image: updates now build reproducible, content-addressed layers and
  no longer bundle non-runtime build sources, so each update downloads far less data.
- Security: refresh Composer and the chat build toolchain to clear known advisories.
- Fix: changing your site's homepage now takes effect immediately. Switching the front
  page in the Globals studio used to need a manual cache clear before visitors saw it.

## 2026-07-20
- Add a security policy (SECURITY.md) — report vulnerabilities privately through GitHub's
  security advisories, with clear response times and a coordinated-disclosure process.
- Add a contribution guide and issue templates for bug reports and feature requests.
- One-click "Deploy to Netlify / Cloudflare / Vercel" buttons in the README, for hosting
  your exported site.

## 2026-07-19
- Add a product demo to the README — watch a site get built from one sentence, then
  exported to static HTML and deployed, as a short video and looping preview.
- Fix: the warm off-white default theme now applies on appliance installs too. New
  appliances boot with it, and existing appliances pick it up on update — without
  overwriting any brand changes you've made.
- New default look: fresh installs open on a warm off-white background with clean
  white cards and softened ink — a calmer, paper-like default. Existing sites keep
  their own brand.
- Maintenance: internal test fixes for the new default theme (no visible change).
- Fix the one-line installer command shown in the README and `install.sh` — it now
  points at the working `https://aincient-labs.com/atelier/install.sh`.

## 2026-07-18
- Sign published images with cosign.
- Appliance image moved to `ghcr.io/aincient-labs/atelier-cms`.
- Composer package renamed to `drupal/atelier`.
- Language switcher for multilingual sites.
- Mistral support and reliable page-building across every AI provider.

## 2026-07-17
- Homebrew install, cleaner page URLs, and a refreshed README.
- Appliance images now ship as native multi-architecture builds.
- Smoother AI setup: connect providers and choose models independently.

## 2026-07-16
- Appliance installs under a consistent "Atelier" identity.
- Fix: in-place upgrades keep your site's front page and settings.
- Fix: long chat messages no longer overflow their bubble.
- Console and sign-in screen bug fixes.
- Appliance now reports unhealthy when the site has no working front door.
- Install with one command — no login required.
- Build the appliance image without a private access token.

## 2026-07-15
- Rebrand to Atelier, and new blog, export & email features.

## 2026-07-12
- Atelier by AIncient Labs — first public snapshot.
