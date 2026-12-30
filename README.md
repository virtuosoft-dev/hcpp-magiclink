# hcpp-magiclink
A plugin for Hestia Control Panel (via hestiacp-pluginable) that makes an entire website domain inaccessible until a magic link URL is first visited.

## Installation
HCPP-MagicLink requires an Ubuntu or Debian based installation of [Hestia Control Panel](https://hestiacp.com) in addition to an installation of [HestiaCP-Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) (version 2.X or higher) to function; please ensure that you have first installed pluginable on your Hestia Control Panel before proceeding. Clone the latest release version (i.e. replace **v1.1.0** below with the latest release version) to the magiclink folder:


```
cd /usr/local/hestia/plugins
sudo git clone --branch v1.1.0 https://github.com/virtuosoft-dev/hcpp-magiclink magiclink
```

## Using MagicLink to Secure a Website Domain
Magic Link will lock down an entire website domain and prevent any visitors from seeing the website regardless of backend technology (HTML, PHP, or NodeJS). Visitors will only see a page 404 for any URLs under the given domain. Under the `Edit Web Domain` page you will find a new `Require secret Magic Link to visit site` option. Use the checkbox to generate a unique URL that you can send to clients to authorize access to your webiste. With Magic Link turned on, your website domain will become invisible to all users unless they first visit the given URL. Clicking the Magic Link URL will automatically copy the URL to your clipboard (see #1, figure 1 below).

<br><img src='screenshot1.png' width='100%'><br>
<sub>Figure 1 - Magic Link URL</sub>

The `Require secret Magic Link to visit site` option is enabled by default for every web domain; untick it and save to turn Magic Link off for a domain (when the user's package allows them to). The off state is remembered, so the checkbox stays unticked and the Magic Link URL field stays hidden after saving and refreshing.

The `Enforce secret Magic Link` option is under the Web section of the Edit Package / Add Package page, below `Enforce WebScale domain user`, and is enabled (checked) by default for every package. While enabled for a user's package, the `Require secret Magic Link to visit site` checkbox on the user's Edit Web Domain page is forced on and disabled, and saves always keep the magic link enabled. Untick it for the package to allow users assigned that package to turn the magic link off in their domains. The setting is stored with the package's other limits in `/usr/local/hestia/data/packages/<package>.pkg` as `MAGICLINK_ENFORCE='yes'` (or `'no'`).

The Magic Link plugin will also change the open website icon to use the Magic Link URL on the `Web` listing screen for any sites that have Magic Link turned on. 

> [!NOTE]
> You must save the form to take effect. Magic Link will regenerate a unique URL (invalidating any prior URL) when you turn off and on the `Require secret MagicLink...` checkbox between saves. The `Regenerate` button next to the Magic Link URL generates a new URL after a confirmation prompt; save the form to apply it and invalidate any prior link. 

> [!TIP]
> Magic Link supports redirects. You can append a `redirect` GET paramter to the Magic Link URL if you want to redirect to a specific subfolder or page on your website. The redirect must be a path on the same website (starting with `/`). For example, appending the string `?redirect=/about-us` to the Magic Link URL example from the screenshot:

```
http://test1.dev.pw/ml_XE40Laj?redirect=/about-us
```
This will automatically authorize the user's web browser to view the entire website domain on `test1.dev.pw` and immediately redirect them to the page at:

```
http://test1.dev.pw/about-us
```

## How it works
Magic Link never edits the web domain's own nginx configuration, so template changes, certificate renewals and Hestia updates cannot break or bypass it. Instead it writes two small generated files into the domain's configuration folder:

* `nginx.conf_magiclink`
* `nginx.ssl.conf_magiclink`

Every Hestia web template already includes these files inside its `server` block (`include .../nginx.conf_*;` and `include .../nginx.ssl.conf_*;`). The generated file sets a flag for requests that carry the magic link cookie or visit the magic link URL itself, and returns 404 for everything else. Because nginx evaluates that server level check before it picks the `location` (and therefore before `proxy_pass` to Apache, `fastcgi_pass` to PHP-FPM, or a NodeJS backend), the same gate covers nginx+apache and nginx+php-fpm installations alike, including static files served directly by nginx.

The generated files are rewritten whenever the magic link changes, and also after a domain rebuild, and the plugin always runs `nginx -t` before reloading: if a generated file were ever rejected, the previous files are restored and nginx keeps running the last good configuration.

> [!NOTE]
> Requests from `127.0.0.1`, `::1` and the server's own IP address are allowed through without the cookie, so loopback requests keep working while a site is private (WordPress Cron, WordPress' REST API loopback, uptime checks running on the server itself). Everything else, including all LAN and internet clients, needs the magic link.

## Support the creator
You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
<div>
         

[<kbd> <br> Donate to this Project <br> </kbd>][KBD]


</div>


<!---------------------------------------------------------------------------->

[KBD]: https://virtuosoft.com/donate

https://virtuosoft.com/donate
