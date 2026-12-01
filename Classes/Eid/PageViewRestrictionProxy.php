<?php

/**
 * (c) Kitodo. Key to digital objects e.V. <contact@kitodo.org>
 *
 * This file is part of the Kitodo and TYPO3 projects.
 *
 * @license GNU General Public License version 3 or later.
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace Kitodo\PresentationPackage\Eid;

use Kitodo\Dlf\Common\AbstractDocument;
use Kitodo\Dlf\Common\Helper;
use Kitodo\Dlf\Common\MetsDocument;
use Kitodo\Dlf\Common\StdOutStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * eID image proxy with access restrictions for plugin 'Page View' of the 'dlf'
 * extension.
 *
 * This is the TYPO3 v13 port of the former eID script
 * `Kitodo\Dlf\Plugin\Eid\PageViewRestrictionProxy`. It behaves like dlf's
 * {@see \Kitodo\Dlf\Eid\PageViewProxy}, but additionally checks whether the
 * requested file may be delivered to the current frontend user:
 *
 * - Only URLs which are literally referenced by the METS file of the document
 *   are delivered, everything else is rejected.
 * - The page (physical structure element) or one of the logical structure
 *   elements it belongs to may be marked as "restricted" in the METS file. A
 *   restriction of a logical element is inherited by all its descendants, a
 *   restricted toplevel element restricts the whole document.
 * - Files of the physical sequence itself (e.g. the PDF of the whole document)
 *   are restricted as soon as anything in the document is restricted.
 * - Restricted files are only delivered to logged in frontend users which are
 *   either member of the administrator group ({@see self::ADMIN_GROUP}) or of
 *   the group configured for the document (`mods:accessGroup`, see {@see self::getDocumentRestrictionGroup()}),
 *   with `Cache-Control: private, no-store`.
 * - Otherwise a placeholder image ({@see self::PLACEHOLDER_URL}) is delivered
 *   with `Cache-Control: private, no-store`.
 * - Internal fulltext requests (`ftxt_token=internal_request` together with
 *   `use=FULLTEXT`, coming from the server itself) bypass the restriction check.
 *
 * Supported query parameters:
 * - `url` (mandatory): The URL to be proxied
 * - `id` (optional): UID of the document the file belongs to. If missing, the
 *   record identifier is derived from the requested URL.
 * - `use` / `fileGrp` (optional): The METS file group the file belongs to
 * - `ftxt_token` (optional): Token for internal fulltext requests
 *
 * The URLs are part of the published METS files and must not change, which is
 * why this stays an eID script instead of becoming a PSR-15 middleware: the
 * core EidHandler short circuits the frontend middleware chain long before
 * `typo3/cms-frontend/authentication` runs, so a middleware reachable under
 * `?eID=` could never see a logged in frontend user. The bootstrap that core
 * skips is done in {@see self::main()}.
 *
 * NOTE: The constants below are installation specific (they were hardcoded in
 * the original eID script) and have to be adapted per installation.
 *
 * @package TYPO3
 * @subpackage presentation_package
 *
 * @access public
 */
class PageViewRestrictionProxy implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Marker sent in the X-Dlf-Proxy response header.
     *
     * Bump this whenever you want to verify on a target system that the
     * deployed code is really the one being executed.
     *
     * @var string
     */
    protected const BUILD_MARKER = '2026-12-01a';

    /**
     * Value of the METS access condition marking a restricted file.
     *
     * @var string
     */
    protected const RESTRICTED = 'restricted';

    /**
     * Title of the frontend user group which may access all restricted files.
     *
     * @var string
     */
    protected const ADMIN_GROUP = 'AdminGroup';

    /**
     * Name of the fulltext file group.
     *
     * @var string
     */
    protected const FULLTEXT_USE_GROUP = 'FULLTEXT';

    /**
     * Name of the download file group.
     *
     * @var string
     */
    protected const DOWNLOAD_USE_GROUP = 'DOWNLOAD';

    /**
     * Token which marks an internal (server side) fulltext request.
     *
     * @var string
     */
    protected const INTERNAL_REQUEST_TOKEN = 'internal_request';

    /**
     * Image which is delivered instead of a restricted file.
     *
     * @var string
     */
    protected const PLACEHOLDER_URL = 'https://digital.martin-opitz-bibliothek.de/fileadmin/placeholder.png';

    /**
     * URL prefix of the image server (IIIF).
     *
     * @var string
     */
    protected const IMAGE_SERVER_PREFIX = 'http://127.0.0.1:8182/iiif/2/';

    /**
     * URL prefix of the fulltext server.
     *
     * @var string
     */
    protected const FULLTEXT_SERVER_PREFIX = 'http://127.0.0.1:8085/';

    /**
     * URL prefix of the download server.
     *
     * @var string
     */
    protected const DOWNLOAD_SERVER_PREFIX = 'http://127.0.0.1:8090/';

    /**
     * URL prefixes which may be proxied at all.
     *
     * Together with {@see self::isValidFileLocation()} this is what actually
     * protects the proxy from being used for arbitrary URLs.
     *
     * @var string[]
     */
    protected const URL_WHITELIST = [
        'http://127.0.0.1:8085/',
        'http://127.0.0.1:8090/',
        'http://127.0.0.1:8182/',
        // 'http://167.86.98.211:8085/',
        // 'http://167.86.98.211:8182/',
    ];

    /**
     * @access protected
     * @var RequestFactory
     */
    protected RequestFactory $requestFactory;

    /**
     * @access protected
     * @var mixed[]
     */
    protected array $extConf;

    /**
     * IDs of the restricted logical structure elements of the requested
     * document, see {@see self::getRestrictedLogicalIds()}.
     *
     * @access protected
     * @var ?string[]
     */
    protected ?array $restrictedLogicalIds = null;

    /**
     * Constructs the instance
     *
     * @access public
     *
     * @return void
     */
    public function __construct()
    {
        $this->requestFactory = GeneralUtility::makeInstance(RequestFactory::class);
        $this->extConf = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('dlf', 'general');
    }

    /**
     * The main method of the eID script.
     *
     * @access public
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function main(ServerRequestInterface $request): ResponseInterface
    {
        // The core EidHandler short circuits the middleware chain before
        // `typo3/cms-frontend/tsfe` and `typo3/cms-frontend/authentication`, so
        // TypoScript, $GLOBALS['TYPO3_REQUEST'] and the frontend user all have
        // to be set up here.
        $request = $this->withStubbedFrontendTypoScript($request);

        // Assigned unconditionally: other middlewares running before the
        // EidHandler may already have put the untouched request there, and
        // Extbase's ConfigurationManager falls back to this global to find the
        // frontend.typoscript attribute. The eID request never continues down
        // the middleware chain, so overwriting it is safe.
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $frontendUser = $this->initializeFrontendUser($request);

        return match ($request->getMethod()) {
            'OPTIONS' => $this->handleOptions($request),
            'GET' => $this->handleGet($request, $frontendUser),
            'HEAD' => $this->handleHead($request, $frontendUser),
            default => GeneralUtility::makeInstance(Response::class)
                ->withStatus(405),
        };
    }

    /**
     * Attach an empty frontend TypoScript setup to the request.
     *
     * `AbstractDocument::__construct()` calls `FormatRepository::useStoragePid()`,
     * which builds an Extbase query, and Extbase's FrontendConfigurationManager
     * insists on the `frontend.typoscript` attribute that only the regular
     * frontend middlewares produce. dlf reads no TypoScript while parsing a
     * document - the storage PID is passed in explicitly and the file groups
     * come from the extension configuration - so an empty setup is enough to
     * let Extbase fall back to its defaults.
     *
     * NOTE: FrontendTypoScript and its setter are marked @internal in the core.
     * If a TYPO3 update changes them, this is the place to look.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     *
     * @return ServerRequestInterface
     */
    protected function withStubbedFrontendTypoScript(ServerRequestInterface $request): ServerRequestInterface
    {
        if ($request->getAttribute('frontend.typoscript') instanceof FrontendTypoScript) {
            return $request;
        }

        $frontendTypoScript = new FrontendTypoScript(new RootNode(), [], [], []);
        $frontendTypoScript->setSetupArray([]);

        return $request->withAttribute('frontend.typoscript', $frontendTypoScript);
    }

    /**
     * Authenticate the frontend user and register it in the context.
     *
     * This is the part of `TYPO3\CMS\Frontend\Middleware\FrontendUserAuthenticator`
     * that eID requests never reach. Registering the aspect matters beyond the
     * restriction check itself, because Helper::whereExpression() resolves the
     * fe_group enable fields through the context.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     *
     * @return FrontendUserAuthentication
     */
    protected function initializeFrontendUser(ServerRequestInterface $request): FrontendUserAuthentication
    {
        $frontendUser = GeneralUtility::makeInstance(FrontendUserAuthentication::class);
        $frontendUser->start($request);
        $frontendUser->fetchGroupData($request);

        GeneralUtility::makeInstance(Context::class)
            ->setAspect('frontend.user', $frontendUser->createUserAspect());

        return $frontendUser;
    }

    /**
     * Return a response that is derived from $response and contains CORS
     * headers to be sent to the client.
     *
     * Every response of this script passes through here, so the X-Dlf-Proxy
     * header is a reliable way to tell whether a response was produced by this
     * class at all - as opposed to an outdated eID registration, a stale
     * OPcache or an HTTP cache in front of the site.
     *
     * @access protected
     *
     * @param ResponseInterface $response
     * @param ServerRequestInterface $request The incoming request.
     *
     * @return ResponseInterface
     */
    protected function withCorsResponseHeaders(
        ResponseInterface $response,
        ServerRequestInterface $request
    ): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin') ?: '*';

        return $response
            ->withHeader('Access-Control-Allow-Methods', 'GET, OPTIONS, HEAD')
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Max-Age', '86400')
            ->withHeader('X-Dlf-Proxy', 'presentation_package/' . self::BUILD_MARKER);
    }

    /**
     * Takes headers listed in $headerNames from $fromResponse, adds them to
     * $toResponse and returns the result.
     *
     * @access protected
     *
     * @param ResponseInterface $fromResponse
     * @param ResponseInterface $toResponse
     * @param string[] $headerNames
     *
     * @return ResponseInterface
     */
    protected function copyHeaders(
        ResponseInterface $fromResponse,
        ResponseInterface $toResponse,
        array $headerNames
    ): ResponseInterface
    {
        $result = $toResponse;

        foreach ($headerNames as $headerName) {
            $headerValues = $fromResponse->getHeader($headerName);
            // Don't include empty header field when not present
            if (!empty($headerValues)) {
                $result = $result->withAddedHeader($headerName, $headerValues);
            }
        }

        return $result;
    }

    /**
     * Handle an OPTIONS request.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    protected function handleOptions(ServerRequestInterface $request): ResponseInterface
    {
        // 204 No Content
        $response = GeneralUtility::makeInstance(Response::class)
            ->withStatus(204);
        return $this->withCorsResponseHeaders($response, $request);
    }

    /**
     * Handle a HEAD request.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     * @param FrontendUserAuthentication $frontendUser
     *
     * @return ResponseInterface
     */
    protected function handleHead(
        ServerRequestInterface $request,
        FrontendUserAuthentication $frontendUser
    ): ResponseInterface
    {
        $url = $this->getValidatedUrl($request);
        if ($url instanceof ResponseInterface) {
            return $this->withCorsResponseHeaders($url, $request);
        }

        $access = $this->checkAccess($request, $url, $frontendUser);
        if ($access['response'] instanceof ResponseInterface) {
            return $this->withCorsResponseHeaders($access['response'], $request);
        }

        $targetUrl = $access['allowed'] ? $url : self::PLACEHOLDER_URL;

        try {
            $targetResponse = $this->requestFactory->request($targetUrl, 'HEAD', [
                'headers' => [
                    'User-Agent' => $this->extConf['userAgent'] ?? 'Kitodo.Presentation',
                ]
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Could not fetch "' . $targetUrl . '": ' . $e->getMessage());
            return new JsonResponse(['message' => 'Could not fetch resource of given URL.'], 500);
        }

        $clientResponse = GeneralUtility::makeInstance(Response::class)
            ->withStatus($targetResponse->getStatusCode());

        $clientResponse = $this->copyHeaders($targetResponse, $clientResponse, [
            'Content-Length',
            'Content-Type',
            'Last-Modified',
        ]);

        if (!$access['allowed'] || $access['restricted']) {
            $clientResponse = $clientResponse->withHeader('Cache-Control', 'private, no-store');
        }

        return $this->withCorsResponseHeaders($clientResponse, $request);
    }

    /**
     * Handle a GET request.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     * @param FrontendUserAuthentication $frontendUser
     *
     * @return ResponseInterface
     */
    protected function handleGet(
        ServerRequestInterface $request,
        FrontendUserAuthentication $frontendUser
    ): ResponseInterface
    {
        $url = $this->getValidatedUrl($request);
        if ($url instanceof ResponseInterface) {
            return $this->withCorsResponseHeaders($url, $request);
        }

        $access = $this->checkAccess($request, $url, $frontendUser);
        if ($access['response'] instanceof ResponseInterface) {
            return $this->withCorsResponseHeaders($access['response'], $request);
        }

        // Deliver the placeholder image instead of the restricted file.
        $targetUrl = $access['allowed'] ? $url : self::PLACEHOLDER_URL;

        try {
            $targetResponse = $this->requestFactory->request($targetUrl, 'GET', [
                'headers' => [
                    'User-Agent' => $this->extConf['userAgent'] ?? 'Kitodo.Presentation',
                ],

                // For performance, don't download content up-front. Rather, we'll
                // download and upload simultaneously.
                // https://docs.guzzlephp.org/en/6.5/request-options.html#stream
                'stream' => true,

                // Don't throw exceptions when a non-success status code is
                // received. We handle these manually.
                'http_errors' => false,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Could not fetch "' . $targetUrl . '": ' . $e->getMessage());
            return new JsonResponse(['message' => 'Could not fetch resource of given URL.'], 500);
        }

        $body = new StdOutStream($targetResponse->getBody());

        $clientResponse = GeneralUtility::makeInstance(Response::class)
            ->withStatus($targetResponse->getStatusCode())
            ->withBody($body);

        $clientResponse = $this->copyHeaders($targetResponse, $clientResponse, [
            'Content-Length',
            'Content-Type',
            'Last-Modified',
        ]);

        // Never cache the placeholder in place of the requested file, nor a
        // restricted file in a shared cache.
        if (!$access['allowed'] || $access['restricted']) {
            $clientResponse = $clientResponse->withHeader('Cache-Control', 'private, no-store');
        }

        return $this->withCorsResponseHeaders($clientResponse, $request);
    }

    /**
     * Get the requested URL and validate it.
     *
     * NOTE: Unlike dlf's PageViewProxy there is no `uHash` check here. The URLs
     * of this proxy are written into the published METS files and never carried
     * a hash, so requiring one would reject every existing file reference. The
     * URL whitelist and the METS cross check in {@see self::checkAccess()} are
     * what restricts this proxy.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     *
     * @return string|ResponseInterface The requested URL or an error response
     */
    protected function getValidatedUrl(ServerRequestInterface $request): string|ResponseInterface
    {
        $url = (string) ($request->getQueryParams()['url'] ?? '');

        if (!Helper::isValidHttpUrl($url)) {
            return new JsonResponse(['message' => 'Did not receive a valid URL.'], 400);
        }

        return $url;
    }

    /**
     * Check whether the requested URL may be delivered to the current frontend
     * user.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     * @param string $url The requested URL
     * @param FrontendUserAuthentication $frontendUser
     *
     * Everything that cannot be verified is denied: a URL which is not
     * referenced by the METS file of the document is rejected, and if the
     * document cannot be determined the placeholder is delivered.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     * @param string $url The requested URL
     * @param FrontendUserAuthentication $frontendUser
     *
     * @return array{allowed: bool, restricted: bool, response: ?ResponseInterface}
     *         If `response` is set, it has to be returned instead of any
     *         content. Otherwise `allowed` determines whether the file itself
     *         or the placeholder is delivered, and `restricted` whether the
     *         delivered file is a restricted one.
     */
    protected function checkAccess(
        ServerRequestInterface $request,
        string $url,
        FrontendUserAuthentication $frontendUser
    ): array
    {
        $denied = ['allowed' => false, 'restricted' => false, 'response' => null];

        if (!$this->isWhitelistedUrl($url)) {
            $denied['response'] = new JsonResponse(['message' => 'The URL is not allowed to be proxied.'], 403);
            return $denied;
        }

        $queryParams = $request->getQueryParams();

        // The file group of the requested file, `use` takes precedence over the
        // legacy `fileGrp` parameter.
        $useGroup = strtoupper((string) ($queryParams['use'] ?? $queryParams['fileGrp'] ?? ''));
        if ($useGroup === 'THUMBNAILS') {
            $useGroup = 'THUMBS';
        }

        $docId = (int) ($queryParams['id'] ?? 0);
        $recordId = $this->getRecordIdFromUrl($url, $useGroup);

        if ($docId === 0 && $recordId === '') {
            // Missing document identifier, return placeholder.
            return $denied;
        }

        $document = $this->getDocument($docId, $recordId);
        if ($document === null) {
            $this->logger->error('Failed to load document with UID "' . $docId . '" / record ID "' . $recordId . '"');
            return $denied;
        }

        // Determine the physical structure element the requested file belongs
        // to. Only URLs which are literally referenced by the METS file of this
        // very document are delivered: a modified URL (e.g. another IIIF size)
        // or an `id` of another document would otherwise bypass the check.
        $page = $this->getPageFromFileLocation($document, $url);
        if ($page === null) {
            $this->logger->warning('URL "' . $url . '" is not referenced by document with UID "' . $docId . '" / record ID "' . $recordId . '"');
            $denied['response'] = new JsonResponse(['error' => 'Image or page not valid'], 403);
            return $denied;
        }

        $pageId = $document->physicalStructure[$page];
        $physicalStructureInfo = $document->physicalStructureInfo[$pageId] ?? [];

        // Check that the requested URL is really referenced by the METS file
        // for the given file group (prevents manipulated URLs).
        $fileId = $physicalStructureInfo['files'][$useGroup] ?? '';
        if ($useGroup !== '' && $fileId !== '') {
            if (!$this->isValidFileLocation($document->getFileLocation($fileId), $url)) {
                $denied['response'] = new JsonResponse(['error' => 'Image or page not valid'], 403);
                return $denied;
            }
        }

        // Page 0 is the physical sequence itself, its files (e.g. the PDF of the
        // whole document) contain every page and are therefore restricted as
        // soon as anything in the document is.
        $isRestricted = $page === 0
            ? $this->isDocumentPartlyRestricted($document)
            : $this->isPageRestricted($document, $pageId);

        if (!$isRestricted || $this->isInternalFulltextRequest($request, $url, $useGroup)) {
            return ['allowed' => true, 'restricted' => $isRestricted, 'response' => null];
        }

        if (!$this->isUserAllowed($frontendUser, $this->getDocumentRestrictionGroup($document))) {
            // Restricted file and insufficient permissions, return placeholder.
            return $denied;
        }

        return ['allowed' => true, 'restricted' => true, 'response' => null];
    }

    /**
     * Check if the request is an internal (server side) fulltext request,
     * which bypasses the restriction check.
     *
     * The token alone is no protection as it is part of the source code, so
     * the request additionally has to come from the server itself and must
     * target the fulltext server.
     *
     * @access protected
     *
     * @param ServerRequestInterface $request
     * @param string $url The requested URL
     * @param string $useGroup The file group of the requested file
     *
     * @return bool
     */
    protected function isInternalFulltextRequest(
        ServerRequestInterface $request,
        string $url,
        string $useGroup
    ): bool
    {
        if (
            ($request->getQueryParams()['ftxt_token'] ?? '') !== self::INTERNAL_REQUEST_TOKEN
            || $useGroup !== self::FULLTEXT_USE_GROUP
            || !str_starts_with($url, self::FULLTEXT_SERVER_PREFIX)
        ) {
            return false;
        }

        $normalizedParams = $request->getAttribute('normalizedParams');
        $remoteAddress = $normalizedParams instanceof NormalizedParams
            ? $normalizedParams->getRemoteAddress()
            : (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $serverAddress = (string) ($request->getServerParams()['SERVER_ADDR'] ?? '');

        return in_array($remoteAddress, ['127.0.0.1', '::1'], true)
            || ($serverAddress !== '' && $remoteAddress === $serverAddress);
    }

    /**
     * Check if the current frontend user may access restricted files of the
     * document.
     *
     * @access protected
     *
     * @param FrontendUserAuthentication $frontendUser
     * @param string $restrictionGroup Title of the frontend user group configured for the document
     *
     * @return bool
     */
    protected function isUserAllowed(FrontendUserAuthentication $frontendUser, string $restrictionGroup): bool
    {
        if (empty($frontendUser->user['username'])) {
            return false;
        }

        $groupTitles = $frontendUser->groupData['title'] ?? [];

        if (in_array(self::ADMIN_GROUP, $groupTitles, true)) {
            return true;
        }

        return $restrictionGroup !== '' && in_array($restrictionGroup, $groupTitles, true);
    }

    /**
     * Load the document either by its UID or by its record identifier.
     *
     * @access protected
     *
     * @param int $uid UID of the document
     * @param string $recordId Record identifier of the document
     *
     * @return ?AbstractDocument
     */
    protected function getDocument(int $uid, string $recordId): ?AbstractDocument
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_dlf_documents');

        if ($uid > 0) {
            $constraint = $queryBuilder->expr()->eq(
                'tx_dlf_documents.uid',
                $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)
            );
        } else {
            $constraint = $queryBuilder->expr()->eq(
                'tx_dlf_documents.record_id',
                $queryBuilder->createNamedParameter($recordId)
            );
        }

        $resArray = $queryBuilder
            ->select(
                'tx_dlf_documents.uid AS uid',
                'tx_dlf_documents.pid AS pid',
                'tx_dlf_documents.location AS location'
            )
            ->from('tx_dlf_documents')
            ->where(
                $constraint,
                Helper::whereExpression('tx_dlf_documents')
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (empty($resArray['location'])) {
            return null;
        }

        return AbstractDocument::getInstance(
            (string) $resArray['location'],
            ['storagePid' => (int) $resArray['pid']]
        );
    }

    /**
     * Extract the record identifier from the requested URL.
     *
     * NOTE: This is installation specific and relies on the naming scheme of
     * the image, fulltext and download servers.
     *
     * @access protected
     *
     * @param string $url The requested URL
     * @param string $useGroup The file group of the requested file
     *
     * @return string The record identifier or an empty string
     */
    protected function getRecordIdFromUrl(string $url, string $useGroup): string
    {
        $prefix = match ($useGroup) {
            self::FULLTEXT_USE_GROUP => self::FULLTEXT_SERVER_PREFIX,
            self::DOWNLOAD_USE_GROUP => self::DOWNLOAD_SERVER_PREFIX,
            default => self::IMAGE_SERVER_PREFIX,
        };

        if (!str_starts_with($url, $prefix)) {
            return '';
        }

        $identifier = str_replace($prefix, '', $url);

        // IIIF identifiers carry the record ID directly, the fulltext and
        // download servers put it into a directory of its own.
        if ($prefix === self::IMAGE_SERVER_PREFIX) {
            return explode('%2F', explode('_', $identifier)[0])[0];
        }

        return explode('%2F', explode('/', explode('_', $identifier)[0])[0])[0];
    }

    /**
     * Determine the number of the physical page the requested file belongs to.
     *
     * This replaces the former `Document::getDmdIdFromFileLocationstring()`.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     * @param string $url The requested URL
     *
     * @return ?int The page number, 0 for files of the physical sequence itself
     *         or null if the file is not referenced by the document at all
     */
    protected function getPageFromFileLocation(AbstractDocument $document, string $url): ?int
    {
        foreach ($document->physicalStructure as $page => $pageId) {
            foreach ($document->physicalStructureInfo[$pageId]['files'] ?? [] as $fileId) {
                if ($this->isValidFileLocation($document->getFileLocation($fileId), $url)) {
                    return (int) $page;
                }
            }
        }

        return null;
    }

    /**
     * Check if the given page is restricted, either by itself or by one of the
     * logical structure elements it belongs to.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     * @param string $pageId ID of the physical structure element
     *
     * @return bool
     */
    protected function isPageRestricted(AbstractDocument $document, string $pageId): bool
    {
        $dmdId = (string) ($document->physicalStructureInfo[$pageId]['dmdId'] ?? '');
        if ($this->getRestriction($document, $dmdId) === self::RESTRICTED) {
            return true;
        }

        $restrictedLogicalIds = $this->getRestrictedLogicalIds($document);

        // A restricted toplevel element restricts every page, even those
        // without a structure link to it.
        if (in_array($document->getToplevelId(), $restrictedLogicalIds, true)) {
            return true;
        }

        $sections = $document->smLinks['p2l'][$pageId] ?? [];

        return array_intersect($sections, $restrictedLogicalIds) !== [];
    }

    /**
     * Check if anything in the document is restricted.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     *
     * @return bool
     */
    protected function isDocumentPartlyRestricted(AbstractDocument $document): bool
    {
        if ($this->getRestrictedLogicalIds($document) !== []) {
            return true;
        }

        foreach ($document->physicalStructureInfo as $physicalStructureInfo) {
            if ($this->getRestriction($document, (string) ($physicalStructureInfo['dmdId'] ?? '')) === self::RESTRICTED) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the IDs of all restricted logical structure elements.
     *
     * A restriction is inherited by all descendants of an element, so a page
     * linked only to a subchapter of a restricted chapter is restricted, too.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     *
     * @return string[]
     */
    protected function getRestrictedLogicalIds(AbstractDocument $document): array
    {
        if ($this->restrictedLogicalIds === null) {
            $this->restrictedLogicalIds = [];
            $this->collectRestrictedLogicalIds($document, $document->tableOfContents, false);
        }

        return $this->restrictedLogicalIds;
    }

    /**
     * Walk the table of contents and collect all restricted elements.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     * @param mixed[] $elements Logical structure elements of one level
     * @param bool $parentRestricted Whether an ancestor is restricted
     *
     * @return void
     */
    protected function collectRestrictedLogicalIds(
        AbstractDocument $document,
        array $elements,
        bool $parentRestricted
    ): void
    {
        foreach ($elements as $element) {
            $isRestricted = $parentRestricted
                || $this->getRestriction($document, (string) ($element['dmdId'] ?? '')) === self::RESTRICTED;

            if ($isRestricted && !empty($element['id'])) {
                $this->restrictedLogicalIds[] = (string) $element['id'];
            }

            $this->collectRestrictedLogicalIds($document, $element['children'] ?? [], $isRestricted);
        }
    }

    /**
     * Get the restriction of the metadata section(s) with the given ID(s).
     *
     * Delegates to {@see MetsDocument::getFileRestriction()}, which reads the
     * custom `mods:accessRestriction` element written by the export.
     * `mods:accessCondition` must not be used: its "Restricted Access" is set
     * on the toplevel element of partly restricted documents, too.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     * @param string $dmdIds Space separated list of metadata section IDs
     *
     * @return string The restriction, e.g. "restricted", or an empty string
     */
    protected function getRestriction(AbstractDocument $document, string $dmdIds): string
    {
        // Only METS documents carry restrictions.
        if (!$document instanceof MetsDocument || trim($dmdIds) === '') {
            return '';
        }

        return strtolower($document->getFileRestriction($dmdIds)) === self::RESTRICTED
            ? self::RESTRICTED
            : '';
    }

    /**
     * Get the title of the frontend user group which may access the restricted
     * files of the document.
     *
     * Delegates to {@see MetsDocument::getDocumentRestrictionGroup()}, which
     * reads the custom `mods:accessGroup` element of the toplevel structure
     * element. The group is not part of the toplevel metadata, as it is not
     * configured as a metadata field.
     *
     * @access protected
     *
     * @param AbstractDocument $document
     *
     * @return string Title of the frontend user group or an empty string
     */
    protected function getDocumentRestrictionGroup(AbstractDocument $document): string
    {
        if (!$document instanceof MetsDocument) {
            return '';
        }

        return $document->getDocumentRestrictionGroup();
    }

    /**
     * Check if the requested URL may be proxied at all.
     *
     * @access protected
     *
     * @param string $url The requested URL
     *
     * @return bool
     */
    protected function isWhitelistedUrl(string $url): bool
    {
        foreach (self::URL_WHITELIST as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the requested URL matches the file location taken from the METS
     * file. The file location may either be the URL itself or a proxy URL which
     * contains the requested URL in its `url` parameter.
     *
     * This replaces the former `PageViewRestrictionProxy::checkUrl()`.
     *
     * @access protected
     *
     * @param string $metsUrl The file location from the METS file
     * @param string $url The requested URL
     *
     * @return bool
     */
    protected function isValidFileLocation(string $metsUrl, string $url): bool
    {
        if ($metsUrl === '') {
            return false;
        }

        if ($metsUrl === $url) {
            return true;
        }

        parse_str((string) parse_url($metsUrl, PHP_URL_QUERY), $parameters);

        return ($parameters['url'] ?? null) === $url;
    }
}
