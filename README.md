# Universally AI Translation for Drupal

Connect a Drupal site to [Universally](https://universally.com/) and let visitors switch languages on public pages. The module is free to install. Translation requires a Universally account. [Plans and pricing](https://universally.com/pricing/)

## Preview requirements

- Drupal 10.3 or later in the 10.x series, or Drupal 11.
- A Drupal account with the **Manage the Universally connection** permission.
- A Universally account with Drupal preview access and permission to create or connect a project for the site's public hostname.

## Install the module

Install the module with Composer:

```sh
composer require drupal/universally_drupal:^1.0
```

For a manual installation, download the source from **Code → Download ZIP** in this repository. Extract it, rename the extracted directory to `universally_drupal`, and place it in `web/modules/contrib/`. If your Drupal installation uses the project root as its document root, use `modules/contrib/`.

In Drupal, open **Extend**, select **Universally AI Translation**, and click **Install**.

## Connect your site

1. Open **Configuration → Web services → Universally AI Translation**.
2. Click **Connect to Universally**, then **Open Universally to approve**. Keep the Drupal tab open.
3. Sign in to Universally. Compare the hostname and connection code, select or create the project for that site, and approve the connection.
4. Return to Drupal and check that the settings show **Connected** and the expected project name.
5. In Universally, add a target language. Open a public page in a signed-out window and use the language switcher. Reload the page to check that the selected language persists.

The module uses OAuth device authorization. Drupal obtains the public script URL for the approved project and attaches it to anonymous public pages on the approved hostname. The code used to approve the connection expires after ten minutes.

## Disconnect or reconnect

Click **Disconnect** in the module settings to remove the translation script and invalidate cached public pages. Select **Connect to Universally** to authorize the same project again. To replace an active connection, select **Reconnect**. The current connection stays active while the replacement request is pending.

## License

[GNU General Public License, version 2 or later](LICENSE).
