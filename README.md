# Table of contents

1. [Personalization for Shopware](#personalization)
    1. [Getting started](#getting-started)
        1. [How it works](#how-it-works)
2. [Installation](#installation)
    1. [Community](#installation-store)
    2. [Zip archive](#installation-zip)
3. [Configuration](#configuration)
    1. [Account Settings Overview](#configuration-account-settings)
    2. [General Settings Overview](#configuration-general-settings)
    3. [Tags Assignment Overview](#configuration-tag-assignment)
    4. [Feature Flags Overview](#configuration-features-flags)
4. [Theme and template overrides](#template-overrides)
    1. [Template order](#template-overrides-order)
    2. [Templates the plugin extends](#template-overrides-list)
    3. [Override rules](#template-overrides-rules)
    4. [Known limitations](#template-overrides-limitations)
    5. [Updating from a version that put Nosto above the theme](#template-overrides-update)
5. [Uninstallation](#uninstallation)
6. [Nosto Plugin Job Scheduling](#job-scheduling)
   1. [Features of Job Scheduling Dashboard](#job-scheduling-features)
   2. [Views of Job Scheduling Dashboard](#job-scheduling-view)
      1. [Listing View](#job-scheduling-view-listing)
      2. [Grouped View](#job-scheduling-view-group)
      3. [Chart View](#job-scheduling-view-chart)
   3. [Auto Load](#job-scheduling-auto-load)
7. [Dependencies](#dependencies)
8. [Development](#development)
   1. [Local Setup](#local-setup)
   2. [Test Setup](#test-setup)

# Personalization for Shopware

Increase your conversion rate and average order value by delivering your customers personalized product recommendations
throughout their shopping journey.

Nosto allows you to deliver every customer a personalized shopping experience through recommendations based on their
unique user behavior - increasing conversion, average order value and customer retention as a result.

[https://nosto.com](https://nosto.com/)

<a name="getting-started"></a>
## Getting started

<a name="how-it-works"></a>
### How it works

The plugin adds new block category called Nosto Components and a block called Nosto in Shopping Experiences. This
element requires element id which can be found in Placements of Campaigns section of your Nosto Admin. The element can
be put in any CMS-page of you shop and the plugin automatically adds product recommendation elements to the
corresponding location when it's configured and active for the sales channel. Basically, cms-element is an empty "div"
placeholder element and this "div" are automatically populated with product recommendations from your shop.

This is possible by mining data from the shop when the user visits the pages. For example, when the user is browsing a
product page, the product information is asynchronously sent to Nosto, that in turn delivers product recommendations
based on that product to the shop and displays them to the user.

The more users that are visiting the site, and the more page views they create, the better and more accurate the
recommendations become.

In addition to the recommendation elements and the real time data gathering, the plugin also includes some behind the
scenes features for keeping the product information up to date and keeping track of orders in the shop.

Every time a product is updated in the shop, e.g. the price is changed, the information is sent to Nosto over an API.
This will sync the data across all the users visiting the shop that will see up-to-date recommendations.

All orders that are placed in the shop are also sent to Nosto. This is done to keep track of the orders that were a
direct result of the product recommendations, i.e. when a user clicks a product in the recommendation, adds it to the
shopping cart and places the order.

Nosto also keeps track of the order statuses, i.e. when an order is changed to
"payed" or "canceled" the order is updated over an API and newsletter subscribers.

All you need to take Nosto into use in your shop, is to create a Nosto account for your shop, install and configure the
plugin in you shop. This is as easy as clicking a button, so read on.

<a name="installation"></a>
# Installation

Plugin can be installed in such ways:

1. Community store (preferred)
2. Zip archive

The commands that need to be executed after installing the plugin from the root of the Shopware installation are:
`./bin/build-administration.sh`
`./bin/build-storefront.sh`

Also, the plugin has the embedded dependency of Nosto Job Scheduler. It's delivered with plugin sources.

<a name="installation-store"></a>
## Community (preferred)

The plugin can be automatically downloaded and installed from within Shopware admin My Extensions section, if you have
connected your Shopware account to the installation. The plugin is found under the Customer account + Personalization
section in My Extensions, or by searching for "nosto". If you can't find it, you can also manually download it from
the [Community store](https://store.shopware.com/). Once you've found the plugin, simply click Download now button on
the plugin page and follow the instructions to activate the plugin.

<a name="installation-zip"></a>
## Zip archive

The plugin can also be installed by uploading zip archive in Shopware admin My Extensions section. The plugin archive
can be downloaded in the [Community store](https://store.shopware.com/). \
If the plugin is set up for local development, the archive can also be generated with `shopware-cli extension zip . --disable-git`.

After this, the plugin can be activated in Shopware admin My Extensions section.

<a name="configuration"></a>
# Configuration

The Nosto plugin has a separate settings page. You can configure values for each sales channel and it's configured languages.

Settings → Extensions → Nosto

<a name="configuration-account-settings"></a>
## Account Settings Overview

There are basic configuration fields and control buttons are located in plugin configuration page marked with digits:

> [!NOTE]
> The account settings are only available for a specific sales channel and language. There are no global account settings.

![Sales Chanels](docs/images/sales-chanels.png?raw=true)

![Account Settings](docs/images/sw-account-settings.png?raw=true)

1. Field which indicates is configured account is enabled for merchandising/product sync.
2. Api validation button, which will validate the tokens mentioned below and the result will be shown in the
   notification windows.
3. Required Field with account id. It can be retrieved in Nosto account (in account settings), additional guides can be
   found [here](https://help.nosto.com/en/articles/613483-settings-account-settings).
4. Required Field with account name. It can be retrieved in Nosto account (in account settings), additional guides can
   be found [here](https://help.nosto.com/en/articles/613483-settings-account-settings).
5. Required Field with Product Token API key (API_PRODUCTS). Is used to synchronize products between Shopware and Nosto
   . The key must be requested from Nosto Technical Support, after which it will appear in authentication tokens section
   in the admin, additional guides can be
   found [here](https://help.nosto.com/en/articles/613616-settings-authentication-tokens).
6. Required Field with Email Token API key, (API_EMAIL). Is used to synchronize emails between Shopware and Nosto . The
   key must be requested from Nosto Technical Support, after which it will appear in authentication tokens section in
   the admin, additional guides can be
   found [here](https://help.nosto.com/en/articles/613616-settings-authentication-tokens).
7. Required Field with GraphQL Token API key, (API_APPS). Is used to synchronize orders, recommendations, segments,
   category merchandising products between Shopware and Nosto . The key must be requested from Nosto Technical Support,
   after which it will appear in authentication tokens section in the admin, additional guides can be
   found [here](https://help.nosto.com/en/articles/613616-settings-authentication-tokens).
8. Required Field with Search Token API key, (API_SEARCH). Is used for all the search requests, when using the plug-and-play
   solution. The key must be requested from Nosto Technical Support, after which it will appear in authentication tokens
   section in the admin, additional guides can be found [here](https://help.nosto.com/en/articles/613616-settings-authentication-tokens).
9. A token for accessing the Rates API. You can request an API token (API_RATES) by getting in touch with Nosto Technical Support. Once the token has been granted, you will be able to find it listed in the authentication tokens section in the admin.

<a name="configuration-general-settings"></a>
## General Settings Overview

Some configurations are only available globally or for a specific channel.

![General Settings](docs/images/general-settings.png?raw=true)

1. By enabling this setting, Nosto tracking JS scripts will be initialized and loaded directly after guest’s very first
   interaction with storefront page. It can be used for prevent storefront performance issues during page loading.
2. **Channel specific** The selected domain will be used for the product URLs during the product sync.

<a name="configuration-tag-assignment"></a>
## Tags Assignment Overview

![Tag Assignment](docs/images/tag-settings.png?raw=true)

All fields displayed in the “Tags assignment“ card are used to transfer product’s custom fields values to the associated
Nosto product entity.
<br>
![Nosto product entity.](docs/images/tag-nosto.png?raw=true)

<a name="configuration-features-flags"></a>
## Features Flags Overview

![Feature Flags](docs/images/features-flags-with-mc.png?raw=true)

This configuration card contains multiple feature toggles which enable/disable what information to send to Nosto with
product data. Also, there is possibility to enabling/disable ratings and reviews. Nosto supports tagging the rating and
review metadata. The rating value and review count metadata can be used for creating advanced recommendation rules to
promote products that are well reviewed.

<a name="template-overrides"></a>
# Theme and template overrides

<a name="template-overrides-order"></a>
## Template order

The plugin follows Shopware's normal template order: the active theme comes first, then Nosto, then other plugins
and apps, then the Shopware Storefront. A theme that defines `views` in its `theme.json` decides the
order itself. The last entry wins:

| `views` in `theme.json`                                            | Order, first wins                         |
|--------------------------------------------------------------------|-------------------------------------------|
| not set                                                            | Theme, Nosto, other plugins, Storefront   |
| `["@Storefront", "@Plugins", "@MyTheme"]`                          | Theme, Nosto, other plugins, Storefront   |
| `["@Storefront", "@MyTheme", "@Plugins"]`                          | Nosto, other plugins, Theme, Storefront   |
| `["@Storefront", "@Plugins", "@MyTheme", "@NostoIntegration"]`     | Nosto, Theme, other plugins, Storefront   |

After changing `theme.json`, run `bin/console theme:refresh` and `bin/console cache:clear`.

<a name="template-overrides-list"></a>
## Templates the plugin extends

All paths are relative to `Resources/views/storefront`.

| Template                                             | Blocks                                                                                          | What Nosto does                                                                   |
|------------------------------------------------------|-------------------------------------------------------------------------------------------------|-----------------------------------------------------------------------------------|
| `base.html.twig`                                     | `base_body_script`                                                                              | Adds tagging and scripts after `parent()`                                         |
| `layout/meta.html.twig`                              | `layout_head_javascript_router`                                                                 | Adds routes after `parent()`                                                      |
| `layout/header/actions/cart-widget.html.twig`        | `layout_header_actions_cart_widget`                                                             | Adds cart and customer tagging after `parent()`                                   |
| `component/product/listing.html.twig`                | `element_product_listing_row`, `element_product_listing_box`                                    | Adds the listing's tracking data before `parent()`, and wraps each product box in an element with click tracking data |
| `component/listing/filter/filter-range.html.twig`    | `component_filter_range`, `component_filter_range_container`                                    | Adds slider options and the slider element around `parent()`                      |
| `page/search/index.html.twig`                        | `page_search_headline_text`                                                                     | Replaces the headline text when Nosto returned results                            |
| `element/cms-element-sidebar-filter.html.twig`       | `element_sidebar_filter`                                                                        | Shows the filters although Nosto results have no Shopware aggregations            |
| `component/listing/filter-panel.html.twig`           | `component_filter_panel_items`                                                                  | Includes `nosto-filter-items.html.twig` when there are Nosto filters, otherwise `parent()` |
| `component/listing/filter/filter-property-select.html.twig` | `component_filter_multi_select_list_item` and the blocks in it                           | Renders Nosto filter options, otherwise `parent()`                                |

<a name="template-overrides-rules"></a>
## Override rules

* Extend the template in your theme at the same path with `sw_extends`, and override the smallest block you need.
  Renaming or copying plugin files is not needed.
* Call `{{ parent() }}` in every block from the table above. The tagging, the click tracking and the Nosto filters come
  from there.
* To change how a Nosto filter is rendered, override `nosto_integration_filter_panel_item_label_text`,
  `nosto_integration_filter_panel_item_range` or `nosto_integration_filter_panel_item_rating` in
  `component/listing/nosto-filter-items.html.twig`.
* A theme that replaces `component_filter_panel_items` keeps the Nosto filters by including them. The template
  renders nothing when there are no Nosto filters:

  ```twig
  {% sw_include '@NostoIntegration/storefront/component/listing/nosto-filter-items.html.twig' %}
  ```

The plugin checks the theme on storefront pages when the Nosto account is enabled or Nosto handles the search or
category listing. When a theme replaces one of the blocks above without `parent()` (or, in
`component_filter_panel_items`, without including `nosto-filter-items.html.twig` with a fixed name), it logs a warning
in the Nosto log once a day for each theme setup. Pages served from the HTTP cache are not checked;
`bin/console cache:clear` runs the check again.

<a name="template-overrides-limitations"></a>
## Known limitations

A theme template at the same path must use `sw_extends`. Without it, it replaces both Shopware's and Nosto's template.

Without `parent()`, or in a block that encloses one of the blocks above and is replaced as a whole, the theme's markup
wins and the Nosto part is missing:

* `base_body_script`, `layout_head_javascript_router`, `layout_header_actions_cart_widget`: tagging and scripts are
  missing, so Nosto does not work correctly.
* `element_product_listing_row`: clicks on product boxes without the tracking wrapper are not tracked, because the
  source of the results shown is unknown.
* `element_product_listing_box`: product clicks are tracked from Shopware's product box instead, an element with the
  class `product-box` and the attribute `data-product-information` inside `.cms-element-product-listing-wrapper`.
  Without them, or without the element that `element_product_listing_row` adds, product clicks are not tracked. Results and their order are not affected.
* `element_sidebar_filter`: the filters are hidden if the theme keeps Shopware's check for aggregations.
* `component_filter_panel_items`: Nosto filters are not shown, unless the theme includes
  `component/listing/nosto-filter-items.html.twig`.
* `component_filter_range`: the filter has number inputs instead of the slider.
* `component_filter_range_container`: the script needs the element with the class `nosto--range-slider`. Without it the
  range filter does not work.
* `page_search_headline_text`: Shopware's headline is shown.

Nosto filters have their own rules:

* Shopware's blocks for single filters, such as `component_filter_panel_item_properties`, and the template
  `component/listing/filter/filter-multi-select-list-item.html.twig` have no effect on Nosto filters.
* `component_filter_property_select_checkox_input`: the checkbox must keep `id="{{ domId ?? id }}"` and
  `value="{{ id }}"`. Shopware's own filters use this block too, and have no `domId`. With another id, labels cannot be
  clicked and the counts are not updated.
* `component_filter_multi_select_list_item_checkbox_input`: the checkbox must keep `id="{{ domId }}"` and
  `value="{{ id }}"`, for the same reason.
* `component_filter_property_select_preview_list_item_label_element` and
  `component_filter_multi_select_list_item_label_element`: the label must keep `for="{{ domId ?? id }}"`, for the same
  reason.
* `component_filter_property_select_preview_list_item`: replaced with Shopware's markup, Nosto filters without swatches
  have no counts, and options with the same value in two filters get the same id, so a label can select the wrong one.
* `component_filter_multi_select_list_item`: replaced with Shopware's markup, Nosto filters have no counts and swatches.
  Options with the same value in two filters get the same id, so a label can select the wrong one.
* `component_filter_property_select_preview`: `displayType` is always `text`. Use `color` and `media` to decide what to
  show.
* Colors that contain `url(` or anything but letters, digits, spaces and `#(),.%/+-_` are not shown.

Other extensions: plugins with a `getTemplatePriority()` above 9999 come before Nosto, and so do apps with an unusual
version, such as `v1.0` or `20250101`.

<a name="template-overrides-update"></a>
## Updating from a version that put Nosto above the theme

Earlier versions always placed Nosto's templates above the active theme. After the update the theme's blocks win.

* Check the theme's overrides against the list above. To keep the old order, add `@NostoIntegration` as the last entry
  of `views` in `theme.json`.
* The plugin no longer overrides `component/pagination.html.twig` and the blocks `element_product_listing_wrapper_content`,
  `element_product_listing_pagination_nav_actions`, `element_product_listing_row`, `element_product_listing_col`,
  `element_product_listing_col_empty`, `element_product_listing_col_empty_alert` and
  `element_product_listing_pagination_nav_bottom` in `component/product/listing.html.twig`.
* The attributes `product-id`, `product-number`, `data-source`, `category-id` and `nosto-analytics` moved from
  `.cms-listing-col` to an element inside it. CSS selectors such as `.cms-listing-col > .card` no longer match.
* The hidden element with `data-nosto-analytics` exists once per page instead of once per product.
* The elements `nosto_result_id`, `nosto_search_type` and `nosto_search_type_reason` moved from the search headline to
  the search tagging at the end of the page.
* The storefront scripts for property and range filters return HTML-escaped values from `getLabels()`. Custom
  scripts must not escape them again, and must decode them to show them as plain text.
* HTML in the snippets `listing.filterRangeActiveMinLabel` and `listing.filterRangeActiveMaxLabel` is shown as text.

<a name="uninstallation"></a>
# Uninstallation

The plugin can be uninstalled from within Shopware admin My Extensions section, with standard shopware flow. More
information can be found [here](https://docs.shopware.com/en/shopware-6-en/extensions/myextensions)

<a name="job-scheduling"></a>
# Nosto Plugin Job Scheduling

Once the plugin is installed and activated, in Shopware 6 administration you should be able to see the menu item under
the Marketing tab which will take us to the Nosto plugin dashboard. Marketing → Nosto Jobs Listing
![Job Navigation](docs/images/job-navigation.png?raw=true)

<a name="job-scheduling-features"></a>
## Features of Job Scheduling Dashboard

Once you are on the Nosto job listing page, you should be able to see the scheduled jobs list.

![Job Navigation Main](docs/images/job-scheduler-main.png?raw=true)

On the job listing page we are able to reach out to the complete job information. After plugin installation all products
can be synced with Nosto via scheduling associated jobs by clicking over the control button “Schedule Full Product
Sync”.

There are 7 columns here with the proper information about the current job.

| Column name                         | Information                                                                                                                                                                                                                                                                                                                                                                                                                                                                    | Screenshot                                              | 
|-------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|---------------------------------------------------------|
| Name                                | Job Name                                                                                                                                                                                                                                                                                                                                                                                                                                                                       | ![Job Name](images/job-scheduler-name.png?raw=true)     |
| Status                              | There are 4 type of statuses: Success, Failed, Running, Pending                                                                                                                                                                                                                                                                                                                                                                                                                | ![Job Status](images/job-scheduler-status.png?raw=true) |
| Started At, Created At, Finished At | Job’s creation, starting and finishing dates.                                                                                                                                                                                                                                                                                                                                                                                                                                  | ![Job Date](images/job-scheduler-date.png?raw=true)     |
| Child jobs                          | In this column we have 3 types of dot badges: <br> **Green** dot badge indicates to us how many successful sub jobs our current job has.<br>**Gray** dot badge indicates to us how many pending sub jobs our current job has. <br>**Red** dot badge indicates to us how many failed sub jobs our current job has.<br>By clicking on the corresponding row of the current job in the sub jobs column pop-up will open with the detailed listed view of the sub jobs of the current job. | ![Child Job](images/job-scheduler-child.gif?raw=true)   |
| Messages                            | In the messages column we can see the colored icons and the numbers in front of them. <br> **Blue**: Indicates to us the quantity of the INFO type messages.<br>**Yellow**: Indicates to us the quantity of the WARNING type messages.<br>**Red**: Indicates to us the quantity of the ERROR type messages.<br>By clicking on the corresponding row of the current job in the messages column the pop-up will open with the messages of the current job.                                   | ![Messages](images/job-scheduler-messages.gif?raw=true) |

<a name="job-scheduling-view"></a>
## Views of Job Scheduling Dashboard
There are 3 different type of dashboard view in Nosto plugin.
View modes can be switched from the dashboard action bar on top of the job listing.

![Switch View](docs/images/job-scheduler-switch-view.png?raw=true)

<a name="job-scheduling-view-listing"></a>
### Listing View

List view is the default view of the dashboard with filtering support.
![Listing View](docs/images/job-scheduler-listing-view.png?raw=true)

<a name="job-scheduling-view-group"></a>
### Grouped view

![Grouped View](docs/images/job-scheduler-grouped-view.gif?raw=true)
The grouped view has 2 types of grouping itself.

1. Group by status
2. Group by Job type.

Grouping types can be switched from the action bar at the top.

![Grouped View](docs/images/job-scheduler-group-change.png?raw=true)

<a name="job-scheduling-view-chart"></a>
### Chart view

Charts view allows us to group the jobs by **type** or by **status** and show them divided by dates.
At the top of the charts bar we have the dropdown selection where we can select the date range:
**30 Days.<br>
14 Days.<br>
7 Days.<br>
Last 24 hours.<br>
Yesterday.**

By clicking on the colored dot badge we can hide/show the chart line and info corresponding to the badge color and the
type/status in front of it.
![Chart View](docs/images/job-scheduler-chart.gif?raw=true)

At the bottom of the charts there are colored dot badges with the chart line name (corresponding to the chart grouping mode status/type).

<a name="job-scheduling-auto-load"></a>
## Auto Load

In the **Actions** at the top of the Nosto dashboard there is a switch field named **Auto Load**.

![Autoload](docs/images/job-scheduler-autoload.png?raw=true)

Job Listing page has auto-reload feature so you don't even need to reload whole page to check job’s execution statuses. 
Listing data refreshes automatically every 1 minute.

Listing page contains all Nosto plugin jobs:

1. **Changelog Entity Sync Operation** - parent backlog events processing operation over the child's - **Marketing Permission Sync Operation** (newsletter), **Order Sync Operation** (New Order, Updated Order events), and **Product Sync Operation**.
2. **Full Catalog Sync Operation** - synchronize products - parent of the **Product Sync Operation**.

<a name="dependencies"></a>
# Dependencies
* [Nosto Job Scheduler](https://github.com/Nosto/shopware6-job-scheduler) which is included in the plugin sources

<a name="development"></a>
# Development

<a name="local-setup"></a>
## Local setup

This setup requires the installation of the [Shopware CLI](https://sw-cli.fos.gg/install/).

1. Install the shop with `shopware-cli project create <folder> <version>`
   - Follow the instructions from the terminal to set up the store
2. Clone or mount the plugin repository into `custom/plugins`. (Symlinking is not supported)
3. Install all plugin dependencies
   1. `composer install`
   2. `npm install`
4. In the store root, run the following command
   1. `bin/console plugin:refresh`
   2. `bin/console plugin:install NostoIntegration --activate --clearCache`

<a name="test-setup"></a>
## Test setup

1. Follow the local setup above
2. Shop folder: `composer require symfony/test-pack --dev`
3. Plugin folder: `composer test`
   - Run this from `custom/plugins/nosto-shopware6`
   - It executes the full PHPUnit suite using `phpunit.xml.dist`
   - The tests will fail for this first run
   - This will create the test database and run the migrations
   - The database name will be the configured DB name suffixed with `_test`
4. Shop folder: Change your database name in the env file to `<databaseName>_test`
5. Shop folder: Run the following command
   1. `bin/console plugin:refresh`
   2. `bin/console plugin:install NostoIntegration --activate --clearCache`

Now you can go back to point 3 and it will run successfully

To run a single test class or method from the plugin folder:

```bash
./vendor/bin/phpunit --configuration=phpunit.xml.dist --filter DailyProductSyncScheduledTaskHandlerTest tests/Unit/Service/ScheduledTask
./vendor/bin/phpunit --configuration=phpunit.xml.dist --filter testRunTriggersTheFullCatalogSyncOncePerDay tests/Unit/Service/ScheduledTask/DailyProductSyncScheduledTaskHandlerTest.php
```
