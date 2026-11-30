# Newsletter Manager

WordPress plugin for schools to upload newsletter PDFs and show them by week, term, and year.

## Install

1. On this repository page, choose **Code**, then **Download ZIP**.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**.
3. Choose the ZIP, click **Install Now**, then **Activate**.

Install it as a plugin. The Appearance → Themes importer will not accept it.

After activation, open **Newsletter Manager** in the admin menu. Authors, editors, and administrators can add and edit newsletters. Settings, including Clear Database, stay limited to administrators. PDFs are stored in `wp-content/uploads/newsletter-manager`. Files already saved inside the plugin folder are moved there the next time someone opens the plugin.

## Shortcodes

Add these to a page or post:

- `[newsletter_list]` shows the current newsletters.
- `[newsletter_term term="1"]` shows one term.
- `[newsletter_week week="1"]` shows one week.
- `[newsletter_latest limit="5"]` shows the latest entries.
- `[newsletter_archive]` shows archived newsletters grouped by year and term.

`order` can be `ASC` or `DESC`.
