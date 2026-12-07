UtilityBundle
=============

# Using form twig template

Add in `config/packages/twig.yaml`
```yaml
twig:
    form_themes:
        - '@NyroDevUtility/Form/nyrodev_form_div_layout.html.twig'
```

# Using `TinymceType`

Add tinymce to your dependancies:  
```
composer require tinymce/tinymce
```

Add tinymce depency your webpack encore config:  
```js
    .addPlugin(new CopyWebpackPlugin({
        patterns: [
            {from: 'vendor/tinymce/tinymce', to: '../tinymce'}
        ]
    }))
```

## Translate Tinymce

Require tinymce npm dependancy:  
```
npm i tinymce-i18n
```

Then copy the language file you need by adding to your webpack encore config:  
```js
    .addPlugin(new CopyWebpackPlugin({
        patterns: [
            {from: 'vendor/tinymce/tinymce', to: '../tinymce'},
            {from: 'vendor/nyrodev/utility-bundle/Resources/public/js/filemanager', to: '../tinymce/plugins/filemanager'},
            {from: 'node_modules/tinymce-i18n/langs8/fr-FR.js', to: '../tinymce/langs/'},
            {
                from: 'node_modules/tinymce-i18n/langs8/fr-FR.js',
                to: '../tinymce/langs/fr.js',
                transform: (input, filename) => {
                    return input.toString().replace('tinymce.addI18n("fr-FR", {', 'tinymce.addI18n("fr", {');
                }
            }
        ]
    }))
```

## Using tinymce browser feature

Add JS and CSS generation to your webpack encore config:  
```js
    .addEntry('css/admin/tinyBrowser', './vendor/nyrodev/utility-bundle/Resources/public/css/tinyBrowser/index.css')
    .addEntry('js/admin/tinyBrowser', './vendor/nyrodev/utility-bundle/Resources/public/js/tinyBrowser/index.js')
```

Add tinymce plugins depency your webpack encore config:  
```js
    .addPlugin(new CopyWebpackPlugin({
        patterns: [
            {from: 'vendor/tinymce/tinymce', to: '../tinymce'},
            {from: 'vendor/nyrodev/utility-bundle/Resources/public/js/filemanager', to: '../tinymce/plugins/filemanager'},
            {from: 'node_modules/tinymce-i18n/langs8/fr-FR.js', to: '../tinymce/langs/'},
            {
                from: 'node_modules/tinymce-i18n/langs8/fr-FR.js',
                to: '../tinymce/langs/fr.js',
                transform: (input, filename) => {
                    return input.toString().replace('tinymce.addI18n("fr-FR", {', 'tinymce.addI18n("fr", {');
                }
            }
        ]
    }))
```

Create a route for the browser page, in `config/routes/browser.yaml`:  
**Be sure to protect this route behind a security firewall!**  
```yaml
tiny_browser:
    path: "%adminPrefix%/tinyBrowser/{type}/{dir}"
    controller: NyroDev\UtilityBundle\Controller\TinymceController::browserAction
    defaults:
        dir: null
    requirements:
        dir: '.+'
```

If you want to enable on every TinymceType by default:
```yaml
nyro_dev_utility:
    browser:
        defaultEnable: true
        defaultRoute: 'tiny_browser'
        allowAddDir: true
```


## Using resize assets URL

Simply import this in your `config/routes/nyrodev.yaml`:
```yaml
nyrodev_assets:
    resource: "@NyroDevUtilityBundle/Resources/config/routingAssets.yaml"
```

Then you can use the `nyrodev_assets_resize` route.


# Using AntiSpam

Simple anti-bot protection for public forms, without any external service:
- honeypot field (hidden by CSS)
- signed timestamp token, injected by JS on submit only after a real user interaction (min delay + max age)
- rate limit per IP and per profile
- detection of randomly generated content (ie: `uMizuxE6NI`), on configured fields

## Assets

Import the JS and CSS in your public assets:
```js
import "./../../vendor/nyrodev/utility-bundle/Resources/public/js/antispam.js";
```
```css
@import "./../../vendor/nyrodev/utility-bundle/Resources/public/css/antispam.css";
```

The CSS only hides `.form_row_dummy_captcha` rows: if your form theme does not generate this class, hide the honeypot field your own way.

## With Symfony forms

Use the `antispam` option on the root form, with `true` for the `default` profile or a profile name:
```php
$form = $this->createForm(ContactType::class, null, [
    'antispam' => true, // or 'contact'
]);
$form->handleRequest($request);
```

It adds a honeypot field (`dummytcha`, kept if already added with `FormService::addDummyCaptcha`) and a hidden token field (`_fts`).  
On submit, every check is done and, depending on the profile `reject.mode`:
- `exception` (default): an `NyroDev\UtilityBundle\Exception\AntiSpamException` (extends `HttpException`) is thrown during `handleRequest`
- `form_error`: an error is added to the root form, which becomes invalid

Gibberish detection uses submitted values of the form fields, indexed by field name.

## Without Symfony forms

Add the hidden token field in your form:
```php
<?php echo $view['nyrodev_antispam']->renderField(); ?>
```
```twig
{{ nyrodev_antispam_field() }}
```

Then check the request in your controller (token is read from the request):
```php
use NyroDev\UtilityBundle\Exception\AntiSpamException;
use NyroDev\UtilityBundle\Services\AntiSpamService;

try {
    $antiSpamService->assert(
        'newsletter', // profile
        honeypotFilled: (bool) $request->request->get('name'),
        data: $request->request->all(), // optional, to enable gibberish detection
    );
} catch (AntiSpamException $e) {
    return $this->json(['message' => $e->getMessage()], $e->getStatusCode());
}
```

Use `$antiSpamService->check(...)` instead to get the rejection reason (or `null`) without exception.

## Configuration

Rejections are logged as warnings in the `antispam` channel.

Every profile inherits from the bundle defaults (see `AntiSpamService::PROFILE_DEFAULTS`), then from the `default` profile.  
Lists and maps of `gibberish` rules replace the inherited value.

```yaml
nyro_dev_utility:
    antispam:
        field_name: _fts                # Hidden token field name
        honeypot_field: dummytcha       # Honeypot field name for Symfony forms
        secret: '%kernel.secret%'       # Secret used to sign tokens
        cache_pool: cache.app           # Cache pool used for rate limit
        log_channel: antispam           # Monolog channel, empty to use default logger
        profiles:
            default:
                min_delay: 3            # Minimum seconds between page display and submit
                max_age: 86400          # Maximum token age in seconds, 0 to disable
                rate_limit: 5           # Maximum submits per IP during rate_window, 0 to disable
                rate_window: 3600       # Rate limit window in seconds
                reject:
                    mode: exception     # exception or form_error (Symfony forms only)
                    status_code: 406    # AntiSpamException status code
                    message: nyrodev.antispam.rejected  # Message or translation key
                gibberish:
                    enabled: true
                    threshold: 2        # Number of suspicious fields needed to reject
                    no_digit: [name, firstname, lastname, city]
                    random_token: [name, firstname, lastname, city]
                    must_contain_space:
                        address: 6      # field: minimum length to check
                        message: 20
                    regex:
                        zipcode: '/^\s*(\d{1,2}|2[AB])\s?\d{3}\s*$/i'  # Not set by default
            newsletter:
                min_delay: 1
```
