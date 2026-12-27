<?php

declare(strict_types=1);

/**
 * campus_events_frontend comes with ABSOLUTELY NO WARRANTY
 * See the GNU GeneralPublic License for more details.
 * https://www.gnu.org/licenses/gpl-2.0
 *
 * Copyright (C) 2026 Brain Appeal GmbH
 *
 * @copyright 2019 Brain Appeal GmbH (www.brain-appeal.com)
 * @license   GPL-2 (www.gnu.org/licenses/gpl-2.0)
 * @link      https://www.campus-events.com/
 */

namespace BrainAppeal\CampusEventsFrontend\Controller;

use BrainAppeal\CampusEventsConnector\Domain\Model\Event;
use BrainAppeal\CampusEventsConnector\Domain\Repository\EventRepository;
use BrainAppeal\CampusEventsFrontend\Domain\Model\Dto\EventDemand;
use BrainAppeal\CampusEventsFrontend\Pagination\NumberedPagination;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Cache\CacheDataCollector;
use TYPO3\CMS\Core\Cache\CacheTag;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Pagination\ArrayPaginator;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Pagination\QueryResultPaginator;
use TYPO3\CMS\Extbase\Persistence\Exception\InvalidQueryException;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Controller\ErrorController;

/**
 * EventController
 */
class EventController extends ActionController
{
    private const EVENT_TABLE = 'tx_campuseventsconnector_domain_model_event';

    public function __construct(protected EventRepository $eventRepository)
    {
    }

    /**
     * action list
     *
     * @return ResponseInterface
     * @throws InvalidQueryException
     */
    public function listAction(): ResponseInterface
    {
        $demand = GeneralUtility::makeInstance(EventDemand::class);
        $this->initializeDemandFromSettings($demand);

        /** @var ContentObjectRenderer $cObj */
        $cObj = $this->request->getAttribute('currentContentObject');
        $languageId = (int)$this->request->getAttribute('language')?->getLanguageId();
        $demand->setCurrentLanguageId($languageId);
        $constraints = $this->createListConstraintsBasedOnSettings($demand);
        $orderByField = ($this->settings['orderBy'] ?? null) === 'end_tstamp' ? 'endTstamp' : 'startTstamp';
        $orderByDirection = ($this->settings['orderDirection'] ?? null) === 'desc' ? 'DESC' : 'ASC';
        $orderBy = [$orderByField => $orderByDirection];
        $events = $this->eventRepository->findListByPid($this->getStoragePageIds(), $constraints, $demand->getLimit(), $orderBy);
        $this->addPaginationViewParams($events);
        $this->addCacheTags('tx_campus_events', self::EVENT_TABLE);
        if ($demand->getMinimumTstamp() !== 0 || $demand->getMaximumTstamp() !== 0) {
            // The timespan filter depends on the current day
            $this->getCacheDataCollector()->restrictMaximumLifetime(max(1, strtotime('tomorrow') - time()));
        }
        $assignedValues = [
            'events' => $events,
            'contentData' => $cObj->data,
            'settings' => $this->settings,
        ];
        $this->view->assignMultiple($assignedValues);
        return $this->htmlResponse();
    }

    /**
     * Returns the pages containing the events: The pages selected in the plugin or the default storage page
     * defined by TypoScript.
     *
     * @return int[]|null NULL, if the events are not restricted to certain pages
     */
    protected function getStoragePageIds(): ?array
    {
        $pageIds = GeneralUtility::intExplode(',', (string)($this->settings['startingpoint'] ?? ''), true);
        if ($pageIds === []) {
            $frameworkConfiguration = $this->configurationManager->getConfiguration(
                ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK
            );
            $storagePid = (string)($frameworkConfiguration['persistence']['storagePid'] ?? '');
            // Extbase uses 0 as default value, if no storagePid is defined
            $pageIds = array_values(array_filter(GeneralUtility::intExplode(',', $storagePid, true)));
        }
        return $pageIds !== [] ? $pageIds : null;
    }

    /**
     * Initializes the event search demand based on the provided settings.
     *
     * @param EventDemand $search The event search instance to be configured.
     */
    protected function initializeDemandFromSettings(EventDemand $search): void
    {
        $filterCategoryMode = $this->settings['filterCategoryMode'] ?? '';
        $search->setFilterCategoryMode($filterCategoryMode);
        $excludeFilterCategories = [];
        if (isset($this->settings['excludeFilterCategories'])) {
            $excludeFilterCategories = GeneralUtility::intExplode(',', $this->settings['excludeFilterCategories'], true);
        }
        $search->setExcludeFilterCategories($excludeFilterCategories);
        $viewLists = GeneralUtility::intExplode(',', (string)($this->settings['viewLists'] ?? ''), true);
        if ($viewLists !== []) {
            $search->setViewLists(array_merge($search->getViewLists(), $viewLists));
        }
        $search->setStoragePage((string)($this->settings['storagePage'] ?? ''));
        $search->setLimit((int)($this->settings['limit'] ?? 0));
        $search->setFilterTimespanDateField($this->settings['timespanDateField'] ?? '');
        $search->setTimespanDateLimit($this->settings['timespan'] ?? '');
    }

    /**
     * Creates a list of constraints based on the provided EventDemand settings.
     *
     * This method generates a set of constraints for querying events based on various
     * parameters such as excluded filter categories, view list IDs, minimum and
     * maximum timestamps, and search terms provided in the EventDemand object.
     *
     * @param EventDemand $demand The EventDemand object containing the filtering settings,
     *                            such as excluded categories, view lists, time spans, and search terms.
     * @return array An array of query constraints generated based on the settings in the EventDemand object.
     */
    protected function createListConstraintsBasedOnSettings(EventDemand $demand): array
    {
        $andConstraints = [];
        $query = $this->eventRepository->createQuery();
        $excludeFilterCategories = $demand->getExcludeFilterCategories();
        $viewListIdList = $demand->getViewLists();
        if ($excludeFilterCategories !== null && $excludeFilterCategories !== []) {
            $filterCategoryConstraints = [];
            foreach ($excludeFilterCategories as $excludeFilterCategory) {
                $filterCategoryConstraints[] = $query->contains('filterCategories', $excludeFilterCategory);
            }
            $hasAnyFilterCategory = $query->logicalOr(...$filterCategoryConstraints);
            if ($demand->getFilterCategoryMode() === 'include') {
                $andConstraints[] = $hasAnyFilterCategory;
            } else {
                $andConstraints[] = $query->logicalNot($hasAnyFilterCategory);
            }
        }
        if ($viewListIdList !== null && $viewListIdList !== []) {
            $viewListsConstraints = [];
            foreach ($viewListIdList as $viewList) {
                $viewListsConstraints[] = $query->contains('viewLists', $viewList);
            }
            $andConstraints[] = $query->logicalOr(...$viewListsConstraints);
        }
        if (($minTstamp = $demand->getMinimumTstamp()) !== 0) {
            $field = 'startTstamp';
            if ($demand->getFilterTimespanDateField() === 'end_tstamp') {
                $field = 'endTstamp';
            }
            $andConstraints[] = $query->greaterThanOrEqual($field, $minTstamp);
        }
        if (($maxTstamp = $demand->getMaximumTstamp()) !== 0) {
            $field = 'endTstamp';
            if ($demand->getFilterTimespanDateField() === 'start_tstamp') {
                $field = 'startTstamp';
            }
            $andConstraints[] = $query->lessThanOrEqual($field, $maxTstamp);
        }
        $searchWords = GeneralUtility::trimExplode(' ', trim(strip_tags((string)$demand->getSearchTerm())), true);
        if ($searchWords !== []) {
            $searchFields = ['name', 'shortDescription'];
            $subConstraints = [];
            foreach ($searchFields as $searchField) {
                foreach ($searchWords as $searchWord) {
                    $subConstraints[] = $query->like($searchField, '%' . $searchWord . '%');
                }
            }
            $andConstraints[] = $query->logicalOr(...$subConstraints);
        }
        return $andConstraints;
    }

    /**
     * Adds pagination parameters to the view for rendering paginated content.
     *
     * @param QueryResultInterface|array $objects The objects to be paginated. Can be a query result or an array of items.
     */
    protected function addPaginationViewParams(QueryResultInterface|array $objects): void
    {
        if ($this->settings['hidePagination'] ?? false) {
            return;
        }
        $paginationConfiguration = $this->settings['list']['paginate'] ?? [];
        $itemsPerPage = (int)($paginationConfiguration['itemsPerPage'] ?? 0);
        if ($itemsPerPage < 1) {
            $itemsPerPage = 100;
        }
        $maximumNumberOfLinks = (int)($paginationConfiguration['maximumNumberOfLinks'] ?? 0);
        $currentPage = max(1, $this->request->hasArgument('currentPage') ? (int)$this->request->getArgument('currentPage') : 1);
        if ($objects instanceof QueryResultInterface && (int)$objects->getQuery()->getLimit() > 0) {
            // The QueryResultPaginator would overwrite the limit of the query
            $objects = $objects->toArray();
        }
        if ($objects instanceof QueryResultInterface) {
            $paginator = new QueryResultPaginator($objects, $currentPage, $itemsPerPage);
        } else {
            $paginator = new ArrayPaginator($objects, $currentPage, $itemsPerPage);
        }

        /** @var NumberedPagination $pagination */
        $pagination = GeneralUtility::makeInstance(NumberedPagination::class, $paginator, $maximumNumberOfLinks);

        // Keep the event of a detail view on the same page, both plugins use the same namespace
        $currentEvent = $this->request->hasArgument('event') ? $this->request->getArgument('event') : null;

        $this->view->assignMultiple([
            'pagination' => [
                'pagination' => $pagination,
                'paginator' => $paginator,
                'insertAbove' => (bool)($paginationConfiguration['insertAbove'] ?? false),
                'insertBelow' => (bool)($paginationConfiguration['insertBelow'] ?? true),
                'event' => is_scalar($currentEvent) ? $currentEvent : null,
            ],
        ]);
    }

    /**
     * action show
     *
     *
     * @param ?Event $event event item
     * @return ResponseInterface
     */
    public function showAction(?Event $event = null): ResponseInterface
    {
        if (!($event instanceof Event)) {
            if (($eventId = (int)($this->settings['event'] ?? 0)) > 0) {
                /** @noinspection CallableParameterUseCaseInTypeContextInspection */
                $event = $this->eventRepository->findByUid($eventId);
            }
            if (!($event instanceof Event)) {
                $message = 'No event found';
                $response = GeneralUtility::makeInstance(ErrorController::class)->pageNotFoundAction(
                    $this->request,
                    $message
                );
                throw new ImmediateResponseException($response, 1590468229);
            }
        }
        /** @var ContentObjectRenderer $cObj */
        $cObj = $this->request->getAttribute('currentContentObject');
        $assignedValues = [
            'event' => $event,
            'contentObjectData' => $cObj->data,
            'settings' => $this->settings,
        ];
        $this->view->assignMultiple($assignedValues);
        $eventUid = (int)$event->getUid();
        $this->addCacheTags('tx_campus_events', 'tx_campus_events_' . $eventUid, self::EVENT_TABLE . '_' . $eventUid);
        return $this->htmlResponse();
    }

    private function addCacheTags(string ...$tags): void
    {
        $cacheTags = array_map(static fn(string $tag): CacheTag => new CacheTag($tag), array_values($tags));
        $this->getCacheDataCollector()->addCacheTags(...$cacheTags);
    }

    private function getCacheDataCollector(): CacheDataCollector
    {
        $cacheDataCollector = $this->request->getAttribute('frontend.cache.collector');
        /** @var CacheDataCollector $cacheDataCollector */
        return $cacheDataCollector;
    }

    protected function getErrorFlashMessage(): bool|string
    {
        return false;
    }
}
