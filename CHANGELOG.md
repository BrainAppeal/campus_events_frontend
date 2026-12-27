# CHANGELOG.md

## 6.1.0 (2026-12-27)

### Fixed
- Fix type error when creating a new list plugin in the backend
- Template layouts: `allowedColPos` is evaluated for layouts from TSconfig and `ext_localconf.php`
- Fix wrong year in event dates at the turn of the year
- Fix output of time ranges without end date
- Exclude events of all selected filter categories, not only of the first one
- Show events of all selected storage pages, not only of the first one
- Limit is respected if the pagination is active
- List and detail plugin can be used on the same page
- Pagination links no longer contain unknown URL parameters
- Update the cached event list after midnight and after editing events in the backend
- Upgrade wizard migrates plugins without saved action to the list plugin and skips unknown actions
- Upgrade wizard no longer changes elements that already use one of the new plugins

### Changed
- If no storage page is selected, `persistence.storagePid` is used. If this is empty as well, the events of all pages are shown
- The time is displayed if start and end time are identical and not midnight
- External links are created with typolink, the external list URL is optional and can be a page
- `insertAbove` and `insertBelow` of the pagination settings are evaluated
- The connector is required in version 6

### Removed
- Pagination settings without effect: `lessPages`, `morePages`, `pagesBefore`, `pagesAfter`

## 6.0.0 (2026-06-01)

### Added:
- compatibility with TYPO3 14.3 LTS

## 5.0.1 (2025-03-26)

### Added:
- Allow filter categories to be used as include and exclude filter.

### Changed
- update itemprop attributes for list items

## 5.0.0 (2024-12-09)

### Added:
- compatibility with TYPO3 13.4 LTS

## 4.0.3 (2024-05-27)

### Changed
- don't show event time, if start and end time are set to midnight on the same date
- Code cleanup

## 4.0.2 (2023-09-26)

### Fixed
- Fix assignment of plugin TypoScript to new content elements

## 4.0.1 (2023-08-29)

### Fixed
- Restore plugin TypoScript used in existing installations  
  Make sure to run the upgrade wizard after updating the extension:  
  `./vendor/bin/typo3 upgrade:run txCampusEventsFrontendPluginUpdater`
 
## 4.0.0 (2023-04-27)

### Added
- compatibility with TYPO3 12 LTS (12.4.0)
