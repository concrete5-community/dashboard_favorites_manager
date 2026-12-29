[![Tests](https://github.com/concrete5-community/dashboard_favorites_manager/actions/workflows/tests.yml/badge.svg)](https://github.com/concrete5-community/dashboard_favorites_manager/actions/workflows/tests.yml)

# Dashboard Favorites Manager: the Concrete CMS missing feature!!

Dashboard Favorites Manager helps Concrete CMS users manage the existing dashboard favorites menu, which is not directly editable in the default interface.

The package adds a dedicated dashboard page where users can add, remove, reorder, import, and export their favorite dashboard links without manually editing user data.

It also **adds an optional star button** to the Concrete CMS toolbar. This button opens a quick menu with the current user's dashboard favorites, making frequently used dashboard pages easier to reach.

Choose **Manual**, **A–Z**, or **Z–A** in the Favorites Manager. The manager and the toolbar star menu use the same order. Switch back to **Manual** at any time to restore your saved order.

Use the built-in search to open dashboard pages or add them to your favorites.

Each user has their own favorites, sorting preference, and toolbar settings.

## Installation

This package requires Concrete CMS 9.2.0 or later.

There are multiple ways to install this package.

### With the Concrete CMS Marketplace

See the [marketplace page](https://market.concretecms.com/products/dashboard-favorites-manager/44e04e58-6579-11f1-b89e-0e1cf28cdc53) of this package.

### With composer

1. run
   ```sh
   composer require concrete5-community/dashboard_favorites_manager
   ```
2. In the Concrete CMS dashboard, go to System & Settings > Extend Concrete > Add Functionality
3. Find Dashboard Favorites Manager in the list of available packages and click Install.

### Manually

1. Go to the [releases page](https://github.com/concrete5-community/dashboard_favorites_manager/releases) page
2. download the `dashboard_favorites_manager-vX.Y.Z.zip` file attached to the release
3. extract it into the `packages` directory of your Concrete CMS installation
4. In the Concrete CMS dashboard, go to System & Settings > Extend Concrete > Add Functionality
5. Find Dashboard Favorites Manager in the list of available packages and click Install.

## Usage

After installation, open Dashboard > Welcome > Dashboard Favorites Manager to manage your dashboard favorites and toolbar options.

## Features

### Favorites Manager

- Manage your Concrete CMS dashboard favorites on a dedicated page
- Add favorites or select one or more favorites to remove
- Open a favorite in a new tab using the arrow beside its path
- Collapse or expand the options panel. It remembers your preference

### Favorites order

- Choose **Manual**, **A–Z**, or **Z–A** for both the manager and the star menu
- In **Manual** mode, drag and drop favorites on desktop or use the up and down controls on smaller screens
- Sort favorites alphabetically by name, including newly added favorites
- When names match, sort by the full path in the same direction, regardless of folder depth
- Switch back to **Manual** to restore your saved order

### Dashboard page search

Real-time search is available in the Favorites Manager. You can also enable it in the toolbar star menu. Both offer the same controls.

- Search dashboard pages by name or path
- Sort results by name or path
- Open a page directly from the results
- Add or remove favorites without leaving the results

When you add or remove a favorite, the star updates in both the manager and the toolbar menu.

### Toolbar

- Show an optional star button for quick access to your favorites
- See the path alongside each favorite when several pages share the same name
- Open a favorite in a new tab from the star menu
- Show optional tooltips for favorites
- Keep the menu open after following a link
- Show the Concrete CMS version in the toolbar
- Add **Clear cache now!** to the menu if you have permission to clear the cache
- Add **Log out** to the menu

### Import and export

- Import favorites from a JSON file with format validation and duplicate detection
- See which favorites were imported, already existed, or were unavailable
- Export favorites to JSON in your saved manual order, even while viewing them alphabetically

### Unavailable pages and data cleanup

- Repair malformed favorites automatically where possible
- Show only accessible dashboard links in the toolbar menu
- Check older URL-only favorites against existing dashboard pages and your permissions
- Automatically remove favorites for deleted pages when the dashboard loads or the toolbar favorites menu is enabled
- Keep unavailable favorites visible in the manager so you can select and remove them without opening the page

## License

This package is licensed under the GNU General Public License v2.0 only.
See the LICENSE file for details.
