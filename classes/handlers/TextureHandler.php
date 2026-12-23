<?php

/**
 * @file plugins/generic/texture/classes/handlers/TextureHandler.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class TextureHandler
 *
 * @ingroup plugins_generic_texture
 *
 * @brief Handle requests for Texture plugin
 */

namespace APP\plugins\generic\texture\classes\handlers;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\plugins\generic\texture\classes\DAR;
use APP\plugins\generic\texture\TexturePlugin;
use APP\publication\Publication;
use APP\submission\Submission;
use APP\template\TemplateManager;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use PKP\db\DAORegistry;
use PKP\file\FileManager;
use PKP\security\authorization\WorkflowStageAccessPolicy;
use PKP\security\Role;
use PKP\submission\GenreDAO;
use PKP\submissionFile\SubmissionFile;

class TextureHandler extends Handler
{
	public Submission $submission;
	public Publication $publication;
	public TexturePlugin $plugin;

	/** XML file being edited (a file of a workflow stage or the JATS of a publication) */
	public ?SubmissionFile $submissionFile = null;

	/** Whether the file being edited is the JATS of a publication */
	public bool $isPublicationJats = false;

	/** Language of the translation (sub-article) being edited; null for the main article */
	public ?string $lang = null;

	public function __construct(TexturePlugin $plugin)
	{
		parent::__construct();

		$this->plugin = $plugin;
		$this->addRoleAssignment(TexturePlugin::AUTHORIZED_ROLES,
			['editor', 'json', 'media']
		);
		// Removing a translation from the JATS of the publication is an editorial decision
		$this->addRoleAssignment(
			[Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT],
			['removeTranslation']
		);
	}

	/**
	 * @copydoc PKPHandler::initialize()
	 */
	public function initialize($request, $args = null): void
	{
		parent::initialize($request);
		$this->submission = Repo::submission()->get((int)$request->getUserVar('submissionId'));

		// The JATS of a publication is edited in that publication (not always the latest one)
		$this->submissionFile = $this->getRequestedFile($request);
		$jatsPublication = $this->submissionFile ? $this->getJatsPublication($this->submissionFile) : null;
		$this->isPublicationJats = $jatsPublication !== null;
		$this->publication = $jatsPublication ?? $this->submission->getLatestPublication();

		// lang (C3): absent or equal to the language of the main article -> main article. The language of
		// the main article is the one written in the JATS (<article xml:lang>), so that changing the
		// submission language after converting does not swap the main article and the translations.
		$requestedLang = DAR::normalizeLang((string)$request->getUserVar('lang'));
		$mainLang = $this->isPublicationJats ? $this->getJatsMainLang() : null;
		$mainLang ??= DAR::normalizeLang($this->publication->getData('locale') ?: $this->submission->getData('locale'));
		$this->lang = ($requestedLang === null || $requestedLang === $mainLang) ? null : $requestedLang;

		$this->setupTemplate($request);
	}

	/**
	 * @copydoc PKPHandler::authorize()
	 */
	public function authorize($request, &$args, $roleAssignments): bool
	{
		// Files of the workflow stages can be opened from the file lists of any stage (as in OJS 3.4),
		// so access is checked against the workflow stage the request comes from. The JATS of a
		// publication is checked against the production stage.
		$stageId = (int)$request->getUserVar('stageId');
		$submissionFile = $this->getRequestedFile($request);
		if ($submissionFile && $this->getJatsPublication($submissionFile)) {
			$stageId = WORKFLOW_STAGE_ID_PRODUCTION;
		}
		$this->addPolicy(
			new WorkflowStageAccessPolicy(
				$request, $args, $roleAssignments, 'submissionId', $stageId)
		);
		return parent::authorize($request, $args, $roleAssignments);
	}

	/**
	 * Display substance editor.
	 */
	public function editor($args, $request): string
	{
		$submissionFile = $this->submissionFile;
		if (!$submissionFile || (int)$submissionFile->getData('submissionId') !== $this->submission->getId()) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
		}
		$stageId = $this->isPublicationJats ? WORKFLOW_STAGE_ID_PRODUCTION : (int)$request->getUserVar('stageId');
		$submissionId = $submissionFile->getData('submissionId');
		if (!$submissionId || !$stageId) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
		}

		$router = $request->getRouter();
		$documentUrl = $router->url($request, null, 'texture', 'json', null, array_filter([
			'submissionId' => $submissionId,
			'submissionFileId' => $submissionFile->getId(),
			'stageId' => $stageId,
			'lang' => $this->lang,
		]));

		$title = $this->getPublicationTitle() ?: __('plugins.generic.texture.name');
		if ($this->lang) {
			$title .= ' [' . $this->lang . ']';
		}

		// Settings and texts for the editor page (editor.js): notices when the version is locked or a save fails
		$editorSettings = [
			'isLocked' => $this->isPublicationLocked(),
			'isReadOnly' => !$this->canEditPublicationJats($request),
			'labels' => [
				'locked' => __('plugins.generic.texture.editor.locked'),
				'readOnly' => __('plugins.generic.texture.editor.readOnly'),
				'saved' => __('plugins.generic.texture.editor.saved'),
				'saveError' => __('plugins.generic.texture.editor.saveError', ['message' => '{message}']),
				'loadError' => __('plugins.generic.texture.editor.loadError', ['message' => '{message}']),
				'httpError' => __('plugins.generic.texture.editor.httpError', ['status' => '{status}']),
				'networkError' => __('plugins.generic.texture.editor.networkError'),
				'close' => __('common.close'),
				'enterFormula' => __('plugins.generic.texture.editor.enterFormula'),
				'altText' => __('plugins.generic.texture.editor.altText'),
				'altTextPlaceholder' => __('plugins.generic.texture.editor.altTextPlaceholder'),
				'epigraph' => __('plugins.generic.texture.editor.epigraph'),
			],
		];

		$templateMgr = TemplateManager::getManager($request);
		$templateMgr->assign([
			'editorSettings' => json_encode($editorSettings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'documentUrl' => $documentUrl,
			'textureUrl' => $request->getBaseUrl() . '/' . $this->plugin->getPluginPath() . '/' . TexturePlugin::PLUGIN_URL,
			'texturePluginUrl' => $request->getBaseUrl() . '/' . $this->plugin->getPluginPath(),
			'title' => $title,
		]);

		return $templateMgr->fetch($this->plugin->getTemplateResource('editor.tpl'));
	}

	/**
	 * Fetch JSON archive.
	 */
	public function json($args, $request): string
	{
		$dar = new DAR();

		$submissionFile = $this->submissionFile;
		if (empty($submissionFile) || (int)$submissionFile->getData('submissionId') !== $this->submission->getId()) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
		}
		$submissionFileId = $submissionFile->getId();
		$method = $_SERVER['REQUEST_METHOD'];

		// The JATS of a published or scheduled publication is read only (C7), and only who can edit the
		// publication in OJS can change its JATS
		if (in_array($method, ['PUT', 'DELETE'])) {
			if ($this->isPublicationLocked()) {
				return $this->errorResponse(Response::HTTP_FORBIDDEN, __('plugins.generic.texture.error.publicationLocked'));
			}
			if (!$this->canEditPublicationJats($request)) {
				return $this->errorResponse(Response::HTTP_FORBIDDEN, __('api.submissions.403.userCantEdit'));
			}
		}

		if ($method === "DELETE") {
			$postData = file_get_contents('php://input');
			$media = (array)json_decode($postData);
			if (empty($media) || empty($media['fileName'])) {
				return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
			}

			// Images of translations are stored with the language prefix
			$fileNames = [strtolower(basename($media['fileName']))];
			if ($this->lang) {
				$fileNames[] = strtolower(DAR::prefixImageName(basename($media['fileName']), $this->lang));
			}

			// An image still referenced anywhere in the stored document is kept: the manuscript is saved
			// before the images are deleted, and the history also has a "delete" for a figure that was
			// moved (cut and paste) or whose deletion was undone. It may also be used by another language.
			try {
				$keep = array_map(
					fn ($href) => strtolower(basename($href)),
					$dar->getImageHrefs(DAR::loadDocument(app()->get('file')->fs->read($submissionFile->getData('path'))))
				);
			} catch (InvalidArgumentException $e) {
				return $this->errorResponse(Response::HTTP_INTERNAL_SERVER_ERROR, $e->getMessage());
			}

			$dependentFilesIterator = Repo::submissionFile()->getCollector()
				->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$submissionFileId])
				->filterBySubmissionIds([$this->submission->getId()])
				->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
				->includeDependentFiles()
				->getMany();

			foreach ($dependentFilesIterator as $dependentFile) {
				$fileName = strtolower(basename((string)$dependentFile->getLocalizedData('name')));
				if (in_array($fileName, $fileNames, true) && !in_array($fileName, $keep, true)) {
					Repo::submissionFile()->delete($dependentFile);
				}
			}

			return $this->okResponse();
		}

		if ($method === "GET") {
			if (!app()->get('file')->fs->fileExists($submissionFile->getData('path'))) {
				return $this->errorResponse(Response::HTTP_NOT_FOUND, __('plugins.generic.texture.error.fileNotFound'));
			}
			try {
				$mediaBlob = $dar->createDarJson($dar, $request, $submissionFile, $this->lang);
			} catch (InvalidArgumentException $e) {
				return $this->errorResponse(Response::HTTP_NOT_FOUND, __('plugins.generic.texture.error.translationNotFound', ['lang' => (string)$this->lang]));
			}
			header('Content-Type: application/json');
			return json_encode($mediaBlob, JSON_UNESCAPED_SLASHES);
		}

		if ($method === "PUT") {
			$postData = file_get_contents('php://input');
			if (empty($postData)) {
				return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
			}

			$postDataJson = json_decode($postData);
			$resources = (isset($postDataJson->archive->resources)) ? (array)$postDataJson->archive->resources : [];
			//todo extract media correctly
			$media = isset($postDataJson->media) ? (array)$postDataJson->media : [];

			if (!empty($media) && array_key_exists("data", $media)) {
				$fileManager = new FileManager();
				$extension = $fileManager->parseFileExtension($media["fileName"]);
				$genreId = $this->getGenreId($request, $extension);
				if (!$genreId) {
					return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
				}

				// Images of a translation are named "{lang}-..." (the manuscript is rewritten the same way)
				$fileName = basename($media['fileName']);
				if ($this->lang) {
					$fileName = DAR::prefixImageName($fileName, $this->lang);
				}

				$mediaBlob = base64_decode(preg_replace('#^data:\w+/[\w.+-]+;base64,#i', '', $media["data"]));
				$tempMediaFile = tempnam(sys_get_temp_dir(), 'texture');
				file_put_contents($tempMediaFile, $mediaBlob);

				$submissionDir = Repo::submissionFile()->getSubmissionDir($request->getContext()->getData('id'), $this->submission->getId());
				$fileId = app()->get('file')->add($tempMediaFile, $submissionDir . '/' . bin2hex(random_bytes(32)) . '.' . $extension);
				unlink($tempMediaFile);

				// The images are found by name: an image with the name of an existing dependent file
				// replaces its content (a new revision) instead of adding a second file with that name
				$existingFile = Repo::submissionFile()->getCollector()
					->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$submissionFileId])
					->filterBySubmissionIds([$this->submission->getId()])
					->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
					->includeDependentFiles()
					->getMany()
					->first(fn ($file) => in_array(
						strtolower($fileName),
						array_map(fn ($name) => strtolower(basename((string)$name)), array_filter((array)$file->getData('name'))),
						true
					));
				if ($existingFile) {
					Repo::submissionFile()->edit($existingFile, [
						'fileId' => $fileId,
						'uploaderUserId' => $request->getUser()->getId(),
					]);
					return $this->okResponse();
				}

				$allowedLocales = $request->getContext()->getData('supportedSubmissionLocales');
				$newSubmissionFile = Repo::submissionFile()->newDataObject();
				$newSubmissionFile->setData('fileId', $fileId);
				// supportedSubmissionLocales is a list of locale codes: use the codes (not the list indexes) as keys
				$newSubmissionFile->setData('name', array_fill_keys(array_values((array)$allowedLocales), $fileName));
				$newSubmissionFile->setData('submissionId', $this->submission->getId());
				$newSubmissionFile->setData('uploaderUserId', $request->getUser()->getId());
				$newSubmissionFile->setData('assocType', Application::ASSOC_TYPE_SUBMISSION_FILE);
				$newSubmissionFile->setData('assocId', $submissionFileId);
				$newSubmissionFile->setData('genreId', $genreId);
				$newSubmissionFile->setData('fileStage', SubmissionFile::SUBMISSION_FILE_DEPENDENT);

				Repo::submissionFile()->add($newSubmissionFile);
			} elseif (!empty($resources) && isset($resources[TexturePlugin::DAR_MANUSCRIPT_FILE]) && is_object($resources[TexturePlugin::DAR_MANUSCRIPT_FILE])) {
				try {
					if (!$this->updateManuscriptFile($request, $resources, $this->submission, $submissionFile)) {
						return $this->errorResponse(Response::HTTP_NOT_FOUND, __('plugins.generic.texture.error.fileNotFound'));
					}
				} catch (InvalidArgumentException $e) {
					return $this->errorResponse(Response::HTTP_BAD_REQUEST, $e->getMessage());
				}
			}
		}

		return $this->okResponse();
	}

	/**
	 * Remove a translation (sub-article) from the JATS of the publication, with the images only it used.
	 * The JATS is saved as a new revision of the same file, as when saving in Texture.
	 */
	public function removeTranslation($args, $request): string
	{
		if (!$request->isPost() || !$request->checkCSRF()) {
			return $this->errorResponse(Response::HTTP_FORBIDDEN, __('form.csrfInvalid'));
		}
		$submissionFile = $this->submissionFile;
		if (!$submissionFile || !$this->isPublicationJats
			|| (int)$submissionFile->getData('submissionId') !== $this->submission->getId()) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('api.404.resourceNotFound'));
		}
		if ($this->isPublicationLocked()) {
			return $this->errorResponse(Response::HTTP_FORBIDDEN, __('plugins.generic.texture.error.publicationLocked'));
		}
		if (!$this->canEditPublicationJats($request)) {
			return $this->errorResponse(Response::HTTP_FORBIDDEN, __('api.submissions.403.userCantEdit'));
		}
		if (!$this->lang || !app()->get('file')->fs->fileExists($submissionFile->getData('path'))) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('plugins.generic.texture.error.translationNotFound', ['lang' => (string)$this->lang]));
		}

		try {
			[$newXml, $orphanImages] = (new DAR())->removeTranslation(
				app()->get('file')->fs->read($submissionFile->getData('path')),
				$this->lang
			);
		} catch (InvalidArgumentException $e) {
			return $this->errorResponse(Response::HTTP_NOT_FOUND, __('plugins.generic.texture.error.translationNotFound', ['lang' => (string)$this->lang]));
		}

		$tempName = tempnam(sys_get_temp_dir(), 'texture');
		file_put_contents($tempName, $newXml);
		$submissionDir = Repo::submissionFile()->getSubmissionDir($request->getContext()->getData('id'), $this->submission->getId());
		$fileId = (int)app()->get('file')->add($tempName, $submissionDir . '/' . uniqid() . '.xml');
		unlink($tempName);
		Repo::submissionFile()->edit($submissionFile, [
			'fileId' => $fileId,
			'uploaderUserId' => $request->getUser()->getId()
		]);

		// Images referenced only by the removed translation
		if ($orphanImages) {
			$dependentFiles = Repo::submissionFile()->getCollector()
				->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$submissionFile->getId()])
				->filterBySubmissionIds([$this->submission->getId()])
				->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
				->includeDependentFiles()
				->getMany();
			foreach ($dependentFiles as $dependentFile) {
				$names = array_map(fn ($name) => strtolower(basename((string)$name)), array_filter((array)$dependentFile->getData('name')));
				if (str_starts_with((string)$dependentFile->getData('mimetype'), 'image/') && array_intersect($names, $orphanImages)) {
					Repo::submissionFile()->delete($dependentFile);
				}
			}
		}

		return $this->okResponse();
	}

	/**
	 * Language of the main article written in the JATS being edited (<article xml:lang>), or null.
	 */
	protected function getJatsMainLang(): ?string
	{
		$path = $this->submissionFile?->getData('path');
		if (!$path || !app()->get('file')->fs->fileExists($path)) {
			return null;
		}
		return DAR::getMainLang(app()->get('file')->fs->read($path));
	}

	/**
	 * Serve an image (dependent file) of the XML document being edited.
	 * Only files attached to an XML file of the authorized submission are served.
	 */
	public function media($args, $request): string
	{
		$fileId = (int)$request->getUserVar('fileId');
		$assocId = (int)$request->getUserVar('assocId');

		$submissionFile = Repo::submissionFile()->get($assocId);
		if (!$submissionFile || (int)$submissionFile->getData('submissionId') !== $this->submission->getId()) {
			throw new NotFoundHttpException();
		}

		$mediaFile = Repo::submissionFile()->getCollector()
			->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$assocId])
			->filterBySubmissionIds([$this->submission->getId()])
			->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
			->includeDependentFiles()
			->getMany()
			->first(fn($file) => (int)$file->getData('fileId') === $fileId);

		if (!$mediaFile || !app()->get('file')->fs->fileExists($mediaFile->getData('path'))) {
			throw new NotFoundHttpException();
		}

		$content = app()->get('file')->fs->read($mediaFile->getData('path'));
		header('Content-Type: ' . $mediaFile->getData('mimetype'));
		header('Content-Length: ' . strlen($content));
		return $content;
	}

	/**
	 * The XML file of the request: submissionFileId (editor, json) or assocId (media).
	 */
	protected function getRequestedFile($request): ?SubmissionFile
	{
		$submissionFileId = (int)($request->getUserVar('submissionFileId') ?: $request->getUserVar('assocId'));
		return $submissionFileId ? Repo::submissionFile()->get($submissionFileId) : null;
	}

	/**
	 * The publication whose JATS is $submissionFile (a SUBMISSION_FILE_JATS file assigned to a
	 * publication of the same submission), or null when it is not the JATS of a publication.
	 */
	protected function getJatsPublication(SubmissionFile $submissionFile): ?Publication
	{
		if ((int)$submissionFile->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_JATS
			|| (int)$submissionFile->getData('assocType') !== Application::ASSOC_TYPE_PUBLICATION) {
			return null;
		}
		$publication = Repo::publication()->get((int)$submissionFile->getData('assocId'));
		if (!$publication || (int)$publication->getData('submissionId') !== (int)$submissionFile->getData('submissionId')) {
			return null;
		}
		return $publication;
	}

	/**
	 * The JATS of a published or scheduled publication can not be modified: a new version is needed (C7).
	 */
	protected function isPublicationLocked(): bool
	{
		return $this->isPublicationJats && in_array(
			(int)$this->publication->getData('status'),
			[Submission::STATUS_PUBLISHED, Submission::STATUS_SCHEDULED],
			true
		);
	}

	/**
	 * The JATS of a publication is part of the publication: as with the JATS API of OJS
	 * (PublicationWritePolicy), it can be changed only by who can edit the publication (managers, and
	 * participants with permission to change the metadata). Files of the workflow stages are not affected.
	 */
	protected function canEditPublicationJats($request): bool
	{
		if (!$this->isPublicationJats) {
			return true;
		}
		$user = $request->getUser();
		return $user && Repo::submission()->canEditPublication($this->submission->getId(), $user->getId());
	}

	/**
	 * Title of the publication in the language being edited (or the localized title).
	 */
	protected function getPublicationTitle(): ?string
	{
		if ($this->lang) {
			foreach ((array)$this->publication->getData('title') as $locale => $title) {
				if ($title && DAR::normalizeLang((string)$locale) === $this->lang) {
					return strip_tags($title);
				}
			}
		}
		$title = $this->publication->getLocalizedData('title');
		return $title ? strip_tags($title) : null;
	}

	/**
	 * Plain text response with an HTTP error status.
	 */
	protected function errorResponse(int $status, string $message): string
	{
		http_response_code($status);
		// OJS 3.5 sends the session cookies after the handler with the status code of this response
		// (PKPSessionGuard::sendCookies), which would otherwise turn every error into a 200
		app()->get(Response::class)->setStatusCode($status);
		header('Content-Type: text/plain; charset=utf-8');
		return $message;
	}

	/**
	 * Plain text OK response.
	 */
	protected function okResponse(): string
	{
		header('Content-Type: text/plain; charset=utf-8');
		return __('common.ok');
	}

	/**
	 * Get genre id.
	 */
	private function getGenreId($request, $extension): null|int
	{
		/** @var GenreDAO $genreDao */
		$genreDao = DAORegistry::getDAO('GenreDAO');
		// All enabled genres: the IMAGE genre is not always configured as a dependent genre
		$genres = $genreDao->getEnabledByContextId($request->getJournal()->getId());

		while ($candidateGenre = $genres->next()) {
			if ($extension) {
				if ($candidateGenre->getKey() == 'IMAGE') {
					return $candidateGenre->getId();
				}
			} else {
				if ($candidateGenre->getKey() == 'MULTIMEDIA') {
					return $candidateGenre->getId();
				}
			}
		}

		return null;
	}

	/**
	 * Update the manuscript XML file with the manuscript saved by Texture.
	 *
	 * The edited parts (body and back of the main article, or of the sub-article of the language
	 * being edited) are replaced in place, and the new content is stored as a new revision of the
	 * same submission file (same submissionFileId, dependent files and revision history).
	 *
	 * @throws InvalidArgumentException when the XML is invalid or the translation does not exist
	 */
	private function updateManuscriptFile($request, $resources, $submission, $submissionFile): int
	{
		$modifiedData = (string)$resources[TexturePlugin::DAR_MANUSCRIPT_FILE]->data;
		$context = $request->getContext();

		if (!app()->get('file')->fs->fileExists($submissionFile->getData('path'))) {
			return 0;
		}
		$manuscriptXml = app()->get('file')->fs->read($submissionFile->getData('path'));
		$mergedXml = (new DAR())->mergeManuscript($manuscriptXml, $modifiedData, $this->lang);

		$tempName = tempnam(sys_get_temp_dir(), 'texture');
		file_put_contents($tempName, $mergedXml);
		$fileManager = new FileManager();
		$extension = $fileManager->parseFileExtension($submissionFile->getData('path'));
		$submissionDir = Repo::submissionFile()->getSubmissionDir($context->getData('id'), $submission->getData('id'));
		$fileId = (int)app()->get('file')->add($tempName, $submissionDir . '/' . uniqid() . '.' . $extension);

		Repo::submissionFile()->edit($submissionFile, [
			'fileId' => $fileId,
			'uploaderUserId' => $request->getUser()->getId()
		]);

		unlink($tempName);

		return $fileId;
	}
}
