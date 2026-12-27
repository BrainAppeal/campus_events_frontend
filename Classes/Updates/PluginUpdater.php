<?php

/**
 * campus_events_frontend comes with ABSOLUTELY NO WARRANTY
 * See the GNU GeneralPublic License for more details.
 * https://www.gnu.org/licenses/gpl-2.0
 *
 * Copyright (C) 2026 Brain Appeal GmbH
 *
 * @copyright 2023 Brain Appeal GmbH (www.brain-appeal.com)
 * @license   GPL-2 (www.gnu.org/licenses/gpl-2.0)
 * @link      https://www.campus-events.com/
 */

namespace BrainAppeal\CampusEventsFrontend\Updates;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Service\FlexFormService;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

#[UpgradeWizard('txCampusEventsFrontendPluginUpdater')]
class PluginUpdater implements UpgradeWizardInterface
{
    public const DEPRECATED_PLUGIN_LIST_TYPE = 'campuseventsfrontend_event';
    public const DEFAULT_CONTROLLER_ACTION = 'Event->list';
    public const MIGRATION_SETTINGS = [
        [
            'switchableControllerActions' => 'Event->list',
            'targetCType' => 'campuseventsfrontend_eventlist',
        ],
        [
            'switchableControllerActions' => 'Event->show',
            'targetCType' => 'campuseventsfrontend_eventshow',
        ],
    ];

    /** @var FlexFormService */
    protected $flexFormService;

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
        $this->flexFormService = GeneralUtility::makeInstance(FlexFormService::class);
    }

    public function getTitle(): string
    {
        return 'EXT:campuseventsfrontend_event: Migrate plugins';
    }

    public function getDescription(): string
    {
        $description = 'The old plugin using switchableControllerActions has been split into separate plugins. ';
        $description .= 'This update wizard migrates all existing plugin settings and changes the plugin';
        $description .= 'to use the new plugins available. Count of plugins: ' . count($this->getMigrationRecords());
        return $description;
    }

    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }

    public function updateNecessary(): bool
    {
        return $this->checkIfWizardIsRequired();
    }

    public function executeUpdate(): bool
    {
        return $this->performMigration();
    }

    public function checkIfWizardIsRequired(): bool
    {
        return count($this->getMigrationRecords()) > 0;
    }

    public function performMigration(): bool
    {
        $records = $this->getMigrationRecords();

        foreach ($records as $record) {
            $flexFormContent = (string)($record['pi_flexform'] ?? '');
            $flexFormData = $flexFormContent !== '' ? GeneralUtility::xml2array($flexFormContent) : [];
            if (!is_array($flexFormData)) {
                // Invalid XML
                $flexFormData = [];
            }
            $flexFormData['data'] = is_array($flexFormData['data'] ?? null) ? $flexFormData['data'] : [];
            $flexForm = $flexFormData['data'] !== []
                ? $this->flexFormService->convertFlexFormContentToArray($flexFormContent)
                : [];
            // The list was the default action of the old plugin, if no action was saved
            $targetCType = $this->getTargetCType(
                (string)($flexForm['switchableControllerActions'] ?? '') ?: self::DEFAULT_CONTROLLER_ACTION
            );
            if ($targetCType === '') {
                // Unknown actions cannot be migrated automatically
                continue;
            }
            $allowedSettings = $this->getAllowedSettingsFromFlexForm($targetCType);

            // Remove flexform data which do not exist in flexform of new plugin
            foreach ($flexFormData['data'] as $sheetKey => $sheetData) {
                foreach ($sheetData['lDEF'] ?? [] as $settingName => $setting) {
                    if (!in_array($settingName, $allowedSettings, true)) {
                        unset($flexFormData['data'][$sheetKey]['lDEF'][$settingName]);
                    }
                }

                // Remove empty sheets
                if (($flexFormData['data'][$sheetKey]['lDEF'] ?? []) === []) {
                    unset($flexFormData['data'][$sheetKey]);
                }
            }

            $newFlexform = count($flexFormData['data']) > 0 ? $this->array2xml($flexFormData) : '';

            $this->updateContentElement($record['uid'], $targetCType, $newFlexform);
        }

        return true;
    }

    protected function getMigrationRecords(): array
    {
        if ((new Typo3Version())->getMajorVersion() >= 14) {
            return [];
        }
        $connectionPool = $this->connectionPool;
        $queryBuilder = $connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return $queryBuilder
            ->select('uid', 'list_type', 'pi_flexform')
            ->from('tt_content')
            ->where(
                // Elements already changed to another type may still contain the old list_type
                $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter('list')),
                $queryBuilder->expr()->eq(
                    'list_type',
                    $queryBuilder->createNamedParameter(self::DEPRECATED_PLUGIN_LIST_TYPE)
                )
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    protected function getTargetCType(string $switchableControllerActions): string
    {
        foreach (self::MIGRATION_SETTINGS as $setting) {
            if ($setting['switchableControllerActions'] === $switchableControllerActions
            ) {
                return $setting['targetCType'];
            }
        }

        return '';
    }

    protected function getAllowedSettingsFromFlexForm(string $listType): array
    {
        $tcaFlexFormDs = $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'];
        $key = '*,' . $listType;
        if (!isset($tcaFlexFormDs[$key])) {
            $key = $listType . ',list';
            if (!isset($tcaFlexFormDs[$key])) {
                return [];
            }
        }
        $flexFormFile = $tcaFlexFormDs[$key];
        $flexFormContent = file_get_contents(GeneralUtility::getFileAbsFileName(substr(trim((string)$flexFormFile), 5)));
        $flexFormData = GeneralUtility::xml2array($flexFormContent);

        // Iterate each sheet and extract all settings
        $settings = [];
        if (!empty($flexFormData['sheets'])) {
            foreach ($flexFormData['sheets'] as $sheet) {
                foreach ($sheet['ROOT']['el'] as $setting => $tceForms) {
                    $settings[] = $setting;
                }
            }
        } elseif (!empty($flexFormData['ROOT'])) {
            foreach ($flexFormData['ROOT']['el'] as $setting => $tceForms) {
                $settings[] = $setting;
            }
        }

        return $settings;
    }

    /**
     * Updates list_type and pi_flexform of the given content element UID
     *
     * @param int $uid
     * @param string $newCType
     * @param string $flexform
     */
    protected function updateContentElement(int $uid, string $newCType, string $flexform): void
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->update('tt_content')
            ->set('CType', $newCType)
            ->set('list_type', '')
            ->set('pi_flexform', $flexform)
            ->where(
                $queryBuilder->expr()->in(
                    'uid',
                    $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)
                )
            )
            ->executeStatement();
    }

    /**
     * Transforms the given array to FlexForm XML
     *
     * @param array $input
     * @return string
     */
    protected function array2xml(array $input = []): string
    {
        $options = [
            'parentTagMap' => [
                'data' => 'sheet',
                'sheet' => 'language',
                'language' => 'field',
                'el' => 'field',
                'field' => 'value',
                'field:el' => 'el',
                'el:_IS_NUM' => 'section',
                'section' => 'itemType',
            ],
            'disableTypeAttrib' => 2,
        ];
        $spaceInd = 4;
        $output = GeneralUtility::array2xml($input, '', 0, 'T3FlexForms', $spaceInd, $options);
        $output = '<?xml version="1.0" encoding="utf-8" standalone="yes" ?>' . "\n" . $output;
        return $output;
    }
}
