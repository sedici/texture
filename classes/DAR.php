<?php

/**
 * @file plugins/generic/texture/classes/DAR.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DAR
 *
 * @ingroup plugins_generic_texture
 *
 * @brief DAR Archive format
 */

namespace APP\plugins\generic\texture\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\texture\TexturePlugin;
use DOMDocument;
use DOMElement;
use DOMImplementation;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use PKP\submissionFile\SubmissionFile;

class DAR
{
	public const XML_NS = 'http://www.w3.org/XML/1998/namespace';
	public const XLINK_NS = 'http://www.w3.org/1999/xlink';

	/**
	 * Creates a DAR JSON file.
	 */
	public function createDarJson(DAR $dar, $request, $submissionFile, ?string $lang = null): array
	{
		$assets = [];
		$manuscript = app()->get('file')->fs->read($submissionFile->getData('path'));
		$translationLang = $dar->findTargetTranslation(self::loadDocument($manuscript), $lang)
			? self::normalizeLang($lang)
			: null;
		$manuscript = $dar->createManuscript($manuscript, $lang);

		$contents = $dar->createManifest($manuscript, $assets);
		$mediaInfos = $dar->createMediaInfo($request, $assets, $translationLang ?? null);

		$resources = [
			TexturePlugin::DAR_MANIFEST_FILE => [
				'encoding' => 'utf8',
				'data' => $contents,
				'size' => strlen($contents),
				'createdAt' => 0,
				'updatedAt' => 0
			],
			TexturePlugin::DAR_MANUSCRIPT_FILE => [
				'encoding' => 'utf8',
				'data' => $manuscript,
				'size' => strlen($manuscript),
				'createdAt' => 0,
				'updatedAt' => 0
			],
		];
		$mediaBlob = [
			'version' => 1,
			'resources' => array_merge($resources, $mediaInfos)
		];
		return $mediaBlob;
	}

	/**
	 * Create the editable manuscript for Texture.
	 *
	 * Without $lang (or with the language of the main article) the editable document has the
	 * body and back of the main article. With the language of a translation it has the body of
	 * the sub-article[@article-type='translation'][@xml:lang=$lang] and, so that its citations
	 * resolve, a back with the references of the main article plus the sub-article's own back.
	 *
	 * @throws InvalidArgumentException when the XML is invalid or the translation does not exist
	 */
	public function createManuscript($manuscript, ?string $lang = null): string
	{
		$domImpl = new DOMImplementation();
		$dtd = $domImpl->createDocumentType("article", "-//NLM//DTD JATS (Z39.96) Journal Archiving and Interchange DTD v1.2 20190208//EN", "JATS-archivearticle1.dtd");
		$editableManuscriptDom = $domImpl->createDocument("", "", $dtd);
		$editableManuscriptDom->encoding = 'UTF-8';

		$manuscriptXmlDom = self::loadDocument($manuscript);
		$xpath = new DOMXpath($manuscriptXmlDom);
		$translation = $this->findTargetTranslation($manuscriptXmlDom, $lang);

		$article = $editableManuscriptDom->createElement('article');
		foreach ($xpath->query('namespace::*', $manuscriptXmlDom->documentElement) as $node) {
			$nodeName = $node->nodeName;
			$nodeValue = $node->nodeValue;
			if ($nodeName !== "xmlns:xlink" && $nodeName !== "xmlns:xml") {
				$article->setAttribute($nodeName, $nodeValue);
			}
		}
		$article->setAttributeNS(
			"http://www.w3.org/2000/xmlns/",
			"xmlns:xlink",
			"http://www.w3.org/1999/xlink"
		);
		$article->setAttribute("article-type", "research-article");
		$documentLang = $translation
			? $translation->getAttributeNS(self::XML_NS, 'lang')
			: $manuscriptXmlDom->documentElement->getAttributeNS(self::XML_NS, 'lang');
		if ($documentLang !== '') {
			$article->setAttributeNS(self::XML_NS, 'xml:lang', $documentLang);
		}

		$editableManuscriptDom->appendChild($article);

		$this->createEmptyMetadata($editableManuscriptDom, $article);

		$manuscriptBody = $translation
			? $xpath->query('body', $translation)
			: $xpath->query("/article/body");
		foreach ($manuscriptBody as $content) {
			$node = $editableManuscriptDom->importNode($content, true);
			$editableManuscriptDom->documentElement->appendChild($node);
		}

		if ($translation) {
			$back = $this->createTranslationBack($editableManuscriptDom, $xpath, $translation);
			if ($back) {
				$article->appendChild($back);
			}
		} else {
			foreach ($xpath->query("/article/back") as $content) {
				$node = $editableManuscriptDom->importNode($content, true);
				$editableManuscriptDom->documentElement->appendChild($node);
			}
		}

		if ($translation) {
			$this->unprefixImageNames($editableManuscriptDom->documentElement, $documentLang);
		}

		$this->simplifyFormulas($editableManuscriptDom->documentElement, (string) $lang);

		$editableXpath = new DOMXPath($editableManuscriptDom);
		foreach ($editableXpath->query('/article/back/ref-list/ref/mixed-citation | /article/back/ref-list/ref/element-citation') as $citation) {
			/** @var DOMElement $citation */
			if (empty($citation->getAttribute('publication-type'))) {
				$citation->setAttribute('publication-type', 'journal');
			}
		}

		return $editableManuscriptDom->saveXML();
	}

	/**
	 * Texture only reads and writes a <tex-math> child of a formula: it loses the MathML, the images and
	 * the <alternatives>. The formulas of $body with something else get an id, if they have none, so that
	 * restoreFormulas() finds them when the document is saved.
	 *
	 * The ids are the same each time for the same document.
	 *
	 * @return array<string,DOMElement> formulas with content that Texture does not support, by id
	 */
	protected function identifyFormulas(DOMElement $body, string $lang): array
	{
		$xpath = new DOMXPath($body->ownerDocument);
		$formulas = [];
		$number = 0;
		$prefix = 'formula-' . ($lang !== '' ? preg_replace('/[^A-Za-z0-9]+/', '-', $lang) . '-' : '');
		foreach ($xpath->query('.//disp-formula | .//inline-formula', $body) as $formula) {
			/** @var DOMElement $formula */
			if (!$xpath->query('*[not(self::label or self::tex-math)]', $formula)->length && $xpath->query('tex-math', $formula)->length) {
				continue;
			}
			if (!$formula->hasAttribute('id')) {
				do {
					$id = $prefix . ++$number;
				} while ($xpath->query('.//*[@id="' . $id . '"]', $body)->length);
				$formula->setAttribute('id', $id);
			}
			$formulas[$formula->getAttribute('id')] = $formula;
		}
		return $formulas;
	}

	/**
	 * TeX that Texture shows for a formula: its own, or a mark if it has none
	 */
	protected function getEditableTex(DOMElement $formula): string
	{
		$xpath = new DOMXPath($formula->ownerDocument);
		$tex = $xpath->query('tex-math | alternatives/tex-math', $formula)->item(0);
		if ($tex && trim($tex->textContent) !== '') {
			return trim($tex->textContent);
		}
		return $xpath->query('.//*[local-name()="math"]', $formula)->length ? '\\text{[MathML]}' : '\\text{[IMG]}';
	}

	/**
	 * Leave the formulas of the editable document with only what Texture supports
	 */
	protected function simplifyFormulas(DOMElement $article, string $lang): void
	{
		$xpath = new DOMXPath($article->ownerDocument);
		$body = $xpath->query('body', $article)->item(0);
		if (!$body) {
			return;
		}
		foreach ($this->identifyFormulas($body, $lang) as $formula) {
			$tex = $this->getEditableTex($formula);
			foreach (iterator_to_array($formula->childNodes) as $child) {
				if ($child->nodeName !== 'label') {
					$formula->removeChild($child);
				}
			}
			$formula->appendChild($article->ownerDocument->createElement('tex-math'))
				->appendChild($article->ownerDocument->createTextNode($tex));
		}
		// Texture does not open a document that has a formula with another content-type
		foreach ($xpath->query('.//disp-formula[@content-type] | .//inline-formula[@content-type]', $body) as $formula) {
			$formula->setAttribute('content-type', 'math/tex');
		}
	}

	/**
	 * Put back the stored formulas that simplifyFormulas() reduced, if their TeX was not changed
	 */
	protected function restoreFormulas(DOMNode $body, ?DOMNode $origBody, string $lang): void
	{
		if (!$body instanceof DOMElement || !$origBody instanceof DOMElement) {
			return;
		}
		$formulas = $this->identifyFormulas($origBody, $lang);
		$xpath = new DOMXPath($body->ownerDocument);
		foreach (iterator_to_array($xpath->query('.//disp-formula[@id] | .//inline-formula[@id]', $body)) as $edited) {
			/** @var DOMElement $edited */
			$original = $formulas[$edited->getAttribute('id')] ?? null;
			$tex = $xpath->query('tex-math', $edited)->item(0);
			if (!$original || $original->nodeName !== $edited->nodeName || trim($tex ? $tex->textContent : '') !== $this->getEditableTex($original)) {
				continue;
			}
			$edited->parentNode->replaceChild($original->cloneNode(true), $edited);
		}
	}

	/**
	 * Back of the editable document of a translation: a single ref-list with the references of the
	 * main article followed by the references of the sub-article, and then the rest of the
	 * sub-article's back (fn-group, ack...).
	 */
	protected function createTranslationBack(DOMDocument $target, DOMXPath $xpath, DOMElement $translation): ?DOMElement
	{
		$back = $target->createElement('back');
		$refList = $target->createElement('ref-list');

		$mainRefList = $xpath->query('/article/back/ref-list')->item(0);
		$mainTitle = $mainRefList ? $xpath->query('title', $mainRefList)->item(0) : null;
		$translationBack = $xpath->query('back', $translation)->item(0);
		$translationRefList = $translationBack ? $xpath->query('ref-list', $translationBack)->item(0) : null;
		$translationTitle = $translationRefList ? $xpath->query('title', $translationRefList)->item(0) : null;
		$title = $translationTitle ?: $mainTitle;
		if ($title) {
			$refList->appendChild($target->importNode($title, true));
		}
		$refCount = 0;
		foreach ($xpath->query('/article/back/ref-list/ref') as $ref) {
			$refList->appendChild($target->importNode($ref, true));
			$refCount++;
		}
		if ($translationRefList) {
			foreach ($xpath->query('ref', $translationRefList) as $ref) {
				$refList->appendChild($target->importNode($ref, true));
				$refCount++;
			}
		}

		$refListAdded = false;
		if ($translationBack) {
			foreach ($translationBack->childNodes as $child) {
				if ($child->isSameNode($translationRefList)) {
					if ($refCount) {
						$back->appendChild($refList);
					}
					$refListAdded = true;
					continue;
				}
				$back->appendChild($target->importNode($child, true));
			}
		}
		if (!$refListAdded && $refCount) {
			$back->appendChild($refList);
		}

		return $back->hasChildNodes() ? $back : null;
	}

	/**
	 * Merge the manuscript saved by Texture into the stored JATS document.
	 *
	 * The edited parts are replaced in place, so the order of the document is kept (front, body,
	 * back and the sub-articles after them):
	 * - main article: /article/body and /article/back;
	 * - translation: the body and back of its sub-article. The references of the main article are
	 *   not written back to the sub-article (they are edited from the main article); references
	 *   created in the translation stay in the back of the sub-article. Images of a translation
	 *   are named "{lang}-...".
	 * The ids of the replaced parts that collide with ids of the rest of the document are renumbered.
	 *
	 * @throws InvalidArgumentException when an XML is invalid or the translation does not exist
	 */
	public function mergeManuscript(string $originalXml, string $editedXml, ?string $lang = null): string
	{
		$origDocument = self::loadDocument($originalXml);
		$editedDocument = self::loadDocument(XMLAmpersandEscaper::escapeAmpersands($editedXml));
		$origXpath = new DOMXPath($origDocument);
		$editedXpath = new DOMXPath($editedDocument);
		$translation = $this->findTargetTranslation($origDocument, $lang);

		$editedBody = $editedXpath->query('/article/body')->item(0);
		$editedBack = $editedXpath->query('/article/back')->item(0);
		$fragments = [];

		if (!$translation) {
			$article = $origDocument->documentElement;
			if ($editedBody) {
				$body = $origDocument->importNode($editedBody, true);
				$origBody = $origXpath->query('/article/body')->item(0);
				$this->restoreFormulas($body, $origBody, (string) $lang);
				$fragments[] = $this->replaceOrInsert(
					$article,
					$origBody,
					$body,
					['back', 'sub-article', 'floats-group', 'response']
				);
			}
			if ($editedBack) {
				$back = $origDocument->importNode($editedBack, true);
				$origRefList = $origXpath->query('/article/back/ref-list')->item(0);
				$this->keepRefListTitle($back, $origRefList ? $origXpath->query('title', $origRefList)->item(0) : null);
				$this->keepMixedCitations($back, $origXpath->query('/article/back/ref-list/ref[@id]'));
				$fragments[] = $this->replaceOrInsert(
					$article,
					$origXpath->query('/article/back')->item(0),
					$back,
					['floats-group', 'sub-article', 'response']
				);
			}
		} else {
			$translationLang = $translation->getAttributeNS(self::XML_NS, 'lang');
			// Images the translation already referenced without the prefix (shared with the main
			// article, older documents) keep their name
			$keepNames = [];
			foreach ($origXpath->query('body | back', $translation) as $part) {
				foreach ($this->getImageHrefs($part) as $href) {
					if (self::prefixImageName($href, $translationLang) !== $href) {
						$keepNames[$href] = true;
					}
				}
			}
			if ($editedBody) {
				$body = $origDocument->importNode($editedBody, true);
				$this->prefixImageNames($body, $translationLang, array_keys($keepNames));
				$origBody = $origXpath->query('body', $translation)->item(0);
				$this->restoreFormulas($body, $origBody, (string) $lang);
				$fragments[] = $this->replaceOrInsert(
					$translation,
					$origBody,
					$body,
					['back', 'floats-group', 'sub-article', 'response']
				);
			}

			$origBack = $origXpath->query('back', $translation)->item(0);
			$back = $editedBack
				? $this->filterTranslationBack($origDocument, $origXpath, $editedBack, $origBack)
				: null;
			if ($back) {
				$this->prefixImageNames($back, $translationLang, array_keys($keepNames));
				$fragments[] = $this->replaceOrInsert(
					$translation,
					$origBack,
					$back,
					['floats-group', 'sub-article', 'response']
				);
			} elseif ($editedBack && $origBack) {
				// Everything left in the back was a reference of the main article
				$translation->removeChild($origBack);
			}
		}

		$this->renumberFragmentIds($origDocument, $fragments);

		return $origDocument->saveXML();
	}

	/**
	 * Back to store in the sub-article from the back saved by Texture: the references whose id is
	 * a reference of the main article are left out.
	 */
	protected function filterTranslationBack(DOMDocument $origDocument, DOMXPath $origXpath, DOMElement $editedBack, ?DOMElement $origBack): ?DOMElement
	{
		$mainRefIds = [];
		foreach ($origXpath->query('/article/back/ref-list/ref[@id]') as $ref) {
			/** @var DOMElement $ref */
			$mainRefIds[$ref->getAttribute('id')] = true;
		}
		$origRefList = $origBack ? $origXpath->query('ref-list', $origBack)->item(0) : null;
		$origTitle = $origRefList ? $origXpath->query('title', $origRefList)->item(0) : null;

		/** @var DOMElement $back */
		$back = $origDocument->importNode($editedBack, true);
		foreach (iterator_to_array($back->childNodes) as $child) {
			if (!$child instanceof DOMElement || $child->nodeName !== 'ref-list') {
				continue;
			}
			$refList = $origDocument->createElement('ref-list');
			foreach (['id', 'content-type'] as $attribute) {
				if ($child->hasAttribute($attribute)) {
					$refList->setAttribute($attribute, $child->getAttribute($attribute));
				}
			}
			// Texture drops the title of the reference list: keep the one the sub-article had (or the
			// one saved by Texture, if any)
			$editedTitle = null;
			foreach ($child->childNodes as $item) {
				if ($item instanceof DOMElement && $item->nodeName === 'title') {
					$editedTitle = $item;
					break;
				}
			}
			if ($editedTitle) {
				$refList->appendChild($editedTitle->cloneNode(true));
			} elseif ($origTitle) {
				$refList->appendChild($origDocument->importNode($origTitle, true));
			}
			$hasRefs = false;
			foreach (iterator_to_array($child->childNodes) as $item) {
				if ($item instanceof DOMElement && $item->nodeName === 'ref') {
					if (isset($mainRefIds[$item->getAttribute('id')])) {
						continue;
					}
					$refList->appendChild($item);
					if ($origBack) {
						$this->keepMixedCitations($item, $origXpath->query('ref-list/ref[@id]', $origBack));
					}
					$hasRefs = true;
				}
			}
			if ($hasRefs) {
				$back->replaceChild($refList, $child);
			} else {
				$back->removeChild($child);
			}
		}

		foreach ($back->childNodes as $child) {
			if ($child instanceof DOMElement) {
				return $back;
			}
		}
		return null;
	}

	/**
	 * Texture keeps only the element-citation of a reference that has both an element-citation and a
	 * mixed-citation (the formatted text, used by JATSParser and by the SciELO export). Put back the
	 * stored mixed-citation of each reference of $node (a back or a ref) whose element-citation was not
	 * changed in Texture; when it was changed, the stored text would be out of date and is left out.
	 */
	protected function keepMixedCitations(DOMNode $node, \DOMNodeList $origRefs): void
	{
		$byId = [];
		foreach ($origRefs as $ref) {
			/** @var DOMElement $ref */
			$byId[$ref->getAttribute('id')] = $ref;
		}
		$refs = $node instanceof DOMElement && $node->nodeName === 'ref'
			? [$node]
			: iterator_to_array((new DOMXPath($node->ownerDocument))->query('descendant::ref[@id]', $node));
		foreach ($refs as $ref) {
			/** @var DOMElement $ref */
			$origRef = $byId[$ref->getAttribute('id')] ?? null;
			if (!$origRef || $this->childElements($ref, 'mixed-citation')) {
				continue;
			}
			$origMixed = $this->childElements($origRef, 'mixed-citation');
			$origElement = $this->childElements($origRef, 'element-citation');
			$element = $this->childElements($ref, 'element-citation');
			if (!$origMixed || count($origElement) !== 1 || count($element) !== 1
				|| self::citationChanged($origElement[0], $element[0])) {
				continue;
			}
			foreach ($origMixed as $mixed) {
				$ref->appendChild($ref->ownerDocument->importNode($mixed, true));
			}
		}
	}

	/**
	 * @return DOMElement[] the child elements of $parent named $name
	 */
	protected function childElements(DOMElement $parent, string $name): array
	{
		$elements = [];
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && $child->nodeName === $name) {
				$elements[] = $child;
			}
		}
		return $elements;
	}

	/**
	 * Whether Texture changed an element-citation: a field with another value, or a new field with
	 * content. The order of the fields, whitespace, empty fields and fields that Texture does not
	 * support (it drops them, like <comment>) do not count as changes.
	 */
	protected static function citationChanged(DOMElement $original, DOMElement $edited): bool
	{
		$fields = function (DOMElement $citation): array {
			$fields = [];
			foreach ($citation->attributes as $attribute) {
				if ($attribute->nodeName !== 'publication-type') {
					$fields['@' . $attribute->nodeName][] = $attribute->nodeValue;
				}
			}
			foreach ($citation->childNodes as $child) {
				if ($child instanceof DOMElement) {
					$value = preg_replace('/\s+/u', ' ', trim($child->textContent));
					if ($value !== '') {
						$fields[$child->nodeName][] = $value;
					}
				}
			}
			return array_map(function ($values) {
				sort($values);
				return $values;
			}, $fields);
		};
		$originalFields = $fields($original);
		foreach ($fields($edited) as $name => $values) {
			if (($originalFields[$name] ?? null) !== $values) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Texture does not keep the <title> of the reference list (it only imports the <ref> elements): put
	 * back the title of the stored reference list as the first child of the first ref-list of $back,
	 * unless that ref-list already has a title.
	 */
	protected function keepRefListTitle(DOMNode $back, ?DOMNode $title): void
	{
		if (!$title) {
			return;
		}
		foreach ($back->childNodes as $refList) {
			if (!$refList instanceof DOMElement || $refList->nodeName !== 'ref-list') {
				continue;
			}
			foreach ($refList->childNodes as $item) {
				if ($item instanceof DOMElement && $item->nodeName === 'title') {
					return;
				}
			}
			$refList->insertBefore($back->ownerDocument->importNode($title, true), $refList->firstChild);
			return;
		}
	}

	/**
	 * Replace $current with $new in place; if there is no $current, insert $new before the first
	 * child of $parent named in $insertBefore (or append it).
	 */
	protected function replaceOrInsert(DOMElement $parent, ?DOMNode $current, DOMNode $new, array $insertBefore): DOMNode
	{
		if ($current) {
			$parent->replaceChild($new, $current);
			return $new;
		}
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && in_array($child->nodeName, $insertBefore, true)) {
				$parent->insertBefore($new, $child);
				return $new;
			}
		}
		$parent->appendChild($new);
		return $new;
	}

	/**
	 * Give unique ids to the elements of the replaced fragments: an id that already exists in the
	 * rest of the document gets the same non-numeric prefix and the next free number, and the
	 * rid attributes of the fragments are rewritten.
	 *
	 * @param DOMNode[] $fragments
	 * @return array<string,string> old id => new id
	 */
	public function renumberFragmentIds(DOMDocument $document, array $fragments): array
	{
		$xpath = new DOMXPath($document);
		$isInFragment = function (DOMNode $node) use ($fragments): bool {
			for ($current = $node; $current; $current = $current->parentNode) {
				foreach ($fragments as $fragment) {
					if ($current->isSameNode($fragment)) {
						return true;
					}
				}
			}
			return false;
		};

		$usedIds = [];
		$outsideIds = [];
		foreach ($xpath->query('//*[@id]') as $element) {
			/** @var DOMElement $element */
			$id = $element->getAttribute('id');
			$usedIds[$id] = true;
			if (!$isInFragment($element)) {
				$outsideIds[$id] = true;
			}
		}

		$map = [];
		foreach ($fragments as $fragment) {
			foreach ($xpath->query('descendant-or-self::*[@id]', $fragment) as $element) {
				/** @var DOMElement $element */
				$id = $element->getAttribute('id');
				if (!isset($outsideIds[$id])) {
					continue;
				}
				if (!isset($map[$id])) {
					$map[$id] = self::nextFreeId($id, $usedIds);
					$usedIds[$map[$id]] = true;
				}
				$element->setAttribute('id', $map[$id]);
			}
		}

		if ($map) {
			foreach ($fragments as $fragment) {
				foreach ($xpath->query('descendant-or-self::*[@rid]', $fragment) as $element) {
					/** @var DOMElement $element */
					$rids = preg_split('/\s+/', trim($element->getAttribute('rid')));
					$element->setAttribute('rid', implode(' ', array_map(fn($rid) => $map[$rid] ?? $rid, $rids)));
				}
			}
		}

		return $map;
	}

	/**
	 * Same non-numeric prefix + the next free number: fig1 -> fig7, sec-2 -> sec-9.
	 */
	public static function nextFreeId(string $id, array $usedIds): string
	{
		$prefix = preg_replace('/\d+$/', '', $id);
		$max = 0;
		$pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/';
		foreach (array_keys($usedIds) as $usedId) {
			if (preg_match($pattern, (string)$usedId, $matches)) {
				$max = max($max, (int)$matches[1]);
			}
		}
		do {
			$candidate = $prefix . (++$max);
		} while (isset($usedIds[$candidate]));
		return $candidate;
	}

	/**
	 * Images of a translation are named "{lang}-{name}": rewrite the xlink:href of the graphics
	 * that do not have the prefix yet (for example, images uploaded from Texture).
	 */
	public function prefixImageNames(DOMNode $fragment, string $lang, array $keep = []): void
	{
		if ($lang === '') {
			return;
		}
		$xpath = new DOMXPath($fragment->ownerDocument);
		$xpath->registerNamespace('xlink', self::XLINK_NS);
		foreach ($xpath->query('descendant-or-self::*[self::graphic or self::inline-graphic][@xlink:href]', $fragment) as $graphic) {
			/** @var DOMElement $graphic */
			$href = $graphic->getAttributeNS(self::XLINK_NS, 'href');
			if (in_array($href, $keep, true)) {
				continue;
			}
			$prefixed = self::prefixImageName($href, $lang);
			if ($prefixed !== $href) {
				$graphic->setAttributeNS(self::XLINK_NS, 'xlink:href', $prefixed);
			}
		}
	}

	/**
	 * The editable document of a translation shows the images without the "{lang}-" prefix: Texture
	 * gives a new image a name that is not used in the document, and it has to see the names as they
	 * will be stored (uploading "image1.png" next to "en-image1.png" would otherwise replace it).
	 * The prefix is added again when saving (prefixImageNames). A name is left as is when the name
	 * without the prefix is also used in the document.
	 */
	public function unprefixImageNames(DOMNode $fragment, string $lang): void
	{
		$lang = (string)self::normalizeLang($lang);
		if ($lang === '') {
			return;
		}
		$hrefs = $this->getImageHrefs($fragment);
		$xpath = new DOMXPath($fragment->ownerDocument);
		$xpath->registerNamespace('xlink', self::XLINK_NS);
		foreach ($xpath->query('descendant-or-self::*[self::graphic or self::inline-graphic][@xlink:href]', $fragment) as $graphic) {
			/** @var DOMElement $graphic */
			$href = $graphic->getAttributeNS(self::XLINK_NS, 'href');
			$unprefixed = self::unprefixImageName($href, $lang);
			if ($unprefixed !== $href && !in_array($unprefixed, $hrefs, true)) {
				$graphic->setAttributeNS(self::XLINK_NS, 'xlink:href', $unprefixed);
			}
		}
	}

	/**
	 * "en-image1.png" -> "image1.png" (no change for URLs or names without the prefix).
	 */
	public static function unprefixImageName(string $name, string $lang): string
	{
		if ($name === '' || $lang === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $name)) {
			return $name;
		}
		$slash = strrpos($name, '/');
		$dir = $slash === false ? '' : substr($name, 0, $slash + 1);
		$base = $slash === false ? $name : substr($name, $slash + 1);
		$prefix = strtolower($lang) . '-';
		if (!str_starts_with(strtolower($base), $prefix) || strlen($base) === strlen($prefix)) {
			return $name;
		}
		return $dir . substr($base, strlen($prefix));
	}

	/**
	 * xlink:href of the graphics and inline graphics of a part of the document.
	 *
	 * @return string[]
	 */
	public function getImageHrefs(DOMNode $fragment): array
	{
		$xpath = new DOMXPath($fragment instanceof DOMDocument ? $fragment : $fragment->ownerDocument);
		$xpath->registerNamespace('xlink', self::XLINK_NS);
		$hrefs = [];
		foreach ($xpath->query('descendant-or-self::*[self::graphic or self::inline-graphic][@xlink:href]', $fragment) as $graphic) {
			/** @var DOMElement $graphic */
			$hrefs[] = $graphic->getAttributeNS(self::XLINK_NS, 'href');
		}
		return array_values(array_unique($hrefs));
	}

	/**
	 * "image1.png" -> "en-image1.png" (no change for URLs or names that already have the prefix).
	 */
	public static function prefixImageName(string $name, string $lang): string
	{
		if ($name === '' || $lang === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $name)) {
			return $name;
		}
		$slash = strrpos($name, '/');
		$dir = $slash === false ? '' : substr($name, 0, $slash + 1);
		$base = $slash === false ? $name : substr($name, $slash + 1);
		if (str_starts_with(strtolower($base), strtolower($lang) . '-')) {
			return $name;
		}
		return $dir . $lang . '-' . $base;
	}

	/**
	 * Remove the translation (sub-article) for $lang from the JATS.
	 *
	 * @return array{0: string, 1: string[]} the new XML and the basenames (lowercase) of the images that
	 *   were referenced only by the removed translation (their dependent files can be deleted)
	 * @throws InvalidArgumentException when $lang is the main article or there is no translation for it
	 */
	public function removeTranslation(string $xml, string $lang): array
	{
		$document = self::loadDocument($xml);
		$translation = $this->findTargetTranslation($document, $lang);
		if (!$translation) {
			throw new InvalidArgumentException('The main article can not be removed');
		}

		$xpath = new DOMXPath($document);
		$xpath->registerNamespace('xlink', self::XLINK_NS);
		$images = [];
		foreach ($xpath->query('.//*[self::graphic or self::inline-graphic][@xlink:href]', $translation) as $graphic) {
			/** @var DOMElement $graphic */
			$images[strtolower(basename($graphic->getAttributeNS(self::XLINK_NS, 'href')))] = true;
		}

		$translation->parentNode->removeChild($translation);
		$newXml = $document->saveXML();

		// Images still referenced by the rest of the document are kept
		$stillUsed = [];
		$remaining = new DOMXPath(self::loadDocument($newXml));
		$remaining->registerNamespace('xlink', self::XLINK_NS);
		foreach ($remaining->query('//*[self::graphic or self::inline-graphic][@xlink:href]') as $graphic) {
			/** @var DOMElement $graphic */
			$stillUsed[strtolower(basename($graphic->getAttributeNS(self::XLINK_NS, 'href')))] = true;
		}

		return [$newXml, array_values(array_diff(array_keys($images), array_keys($stillUsed)))];
	}

	/**
	 * Two-letter language of the main article of a JATS (<article xml:lang>), null when absent.
	 */
	public static function getMainLang(string $xml): ?string
	{
		try {
			$document = self::loadDocument($xml);
		} catch (\Throwable $e) {
			return null;
		}
		return self::normalizeLang($document->documentElement->getAttributeNS(self::XML_NS, 'lang'));
	}

	/**
	 * The sub-article[@article-type='translation'] edited for $lang, or null for the main article
	 * ($lang empty or equal to the xml:lang of the article).
	 *
	 * @throws InvalidArgumentException when there is no translation for $lang
	 */
	public function findTargetTranslation(DOMDocument $document, ?string $lang): ?DOMElement
	{
		$lang = self::normalizeLang($lang);
		if ($lang === null) {
			return null;
		}
		$xpath = new DOMXPath($document);
		$translation = $xpath->query("/article/sub-article[@article-type='translation'][@xml:lang='{$lang}']")->item(0);
		if ($translation instanceof DOMElement) {
			return $translation;
		}
		if (self::normalizeLang($document->documentElement->getAttributeNS(self::XML_NS, 'lang')) === $lang) {
			return null;
		}
		throw new InvalidArgumentException("There is no translation (sub-article) for the language {$lang}.");
	}

	/**
	 * Languages of the document: xml:lang of the article first, then those of the translations.
	 *
	 * @return array{main: ?string, translations: string[]}
	 */
	public function getLanguages(string $xml): array
	{
		$document = self::loadDocument($xml);
		$xpath = new DOMXPath($document);
		$translations = [];
		foreach ($xpath->query("/article/sub-article[@article-type='translation'][@xml:lang]") as $translation) {
			/** @var DOMElement $translation */
			$lang = self::normalizeLang($translation->getAttributeNS(self::XML_NS, 'lang'));
			if ($lang !== null) {
				$translations[] = $lang;
			}
		}
		return [
			'main' => self::normalizeLang($document->documentElement->getAttributeNS(self::XML_NS, 'lang')),
			'translations' => array_values(array_unique($translations)),
		];
	}

	/**
	 * Two-letter language code of xml:lang from an OJS locale or a language code:
	 * es -> es, pt_BR -> pt, en-US -> en. Null when empty or invalid.
	 */
	public static function normalizeLang(?string $localeOrLang): ?string
	{
		$lang = strtolower(explode('_', str_replace('-', '_', trim((string)$localeOrLang)))[0]);
		return preg_match('/^[a-z]{2,3}$/', $lang) ? $lang : null;
	}

	/**
	 * @throws InvalidArgumentException
	 */
	public static function loadDocument(string $xml): DOMDocument
	{
		$document = new DOMDocument('1.0', 'utf-8');
		$previous = libxml_use_internal_errors(true);
		$loaded = $xml !== '' && $document->loadXML($xml);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$loaded || !$document->documentElement) {
			throw new InvalidArgumentException('Unable to load the XML document.');
		}
		return $document;
	}

	/**
	 * Build TexturePlugin::DAR_MANIFEST_FILE from XML document.
	 */
	public function createManifest($manuscriptXml, &$assets)
	{
		$dom = new DOMDocument();
		if (!$dom->loadXML($manuscriptXml)) {
			exit("Unable to load XML document content in DOM in order to generate manifest XML.");
		}

		$k = 0;
		$assets = [];
		$figElements = $dom->getElementsByTagName('fig');
		foreach ($figElements as $figure) {
			$pos = $k + 1;
			$figItem = $figElements->item($k);
			$graphic = $figItem->getElementsByTagName('graphic');
			if (sizeof($graphic) > 0) {

				// figure without graphic?
				if (!$figItem || !$graphic) {
					continue;
				}

				// get fig id
				$figId = null;
				if ($figItem->hasAttribute('id')) {
					$figId = $figItem->getAttribute('id');
				} else {
					$figId = "ojs-fig-{$pos}";
				}

				// get path
				$figGraphPath = $graphic->item(0)->getAttribute('xlink:href');

				// save assets
				$assets[] = [
					'id' => $figId,
					'type' => 'image/jpg',
					'path' => $figGraphPath,
				];
			}
			$k++;
		}

		$sxml = simplexml_load_string('<dar><documents><document id="manuscript" type="article" path="manuscript.xml" /></documents><assets></assets></dar>');
		foreach ($assets as $asset) {
			$assetNode = $sxml->assets->addChild('asset');
			$assetNode->addAttribute('id', $asset['id']);
			$assetNode->addAttribute('type', $asset['type']);
			$assetNode->addAttribute('path', $asset['path']);
		}

		return $sxml->asXML();
	}

	/**
	 * Build media info.
	 */
	public function createMediaInfo($request, $assets, ?string $lang = null): array
	{
		$infos = [];
		$router = $request->getRouter();
		$dispatcher = $router->getDispatcher();

		$submissionFileId = $request->getUserVar('submissionFileId');
		$stageId = $request->getUserVar('stageId');
		$submissionId = $request->getUserVar('submissionId');
		// build mapping to assets file paths

		$dependentFilesIterator = Repo::submissionFile()->getCollector()
			->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$submissionFileId])
			->filterBySubmissionIds([$submissionId])
			->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
			->includeDependentFiles()
			->getMany();

		// Match each image referenced in the manuscript with its dependent file by file name
		// (case-insensitive basename), and key the media info by the path used in the XML.
		$byBasename = [];
		foreach ($dependentFilesIterator as $dependentFile) {
			$fileName = $dependentFile->getLocalizedData('name');
			if ($fileName) {
				$byBasename[strtolower(basename($fileName))] = $dependentFile;
			}
		}

		foreach ((array)$assets as $asset) {
			if (empty($asset['path'])) {
				continue;
			}
			// In a translation the editor shows the images without the "{lang}-" prefix of the stored name
			$baseName = strtolower(basename($asset['path']));
			$dependentFile = ($lang ? ($byBasename[strtolower(self::prefixImageName($baseName, $lang))] ?? null) : null)
				?? $byBasename[$baseName] ?? null;
			if (!$dependentFile) {
				continue;
			}

			$url = $dispatcher->url($request, Application::ROUTE_PAGE, null, 'texture', 'media', null,
				[
					'submissionId' => $submissionId,
					'stageId' => $stageId,
					'assocId' => $submissionFileId,
					'fileId' => $dependentFile->getData('fileId')
				]);

			$infos[$asset['path']] = [
				'encoding' => 'url',
				'data' => $url
			];
		}

		return $infos;
	}

	/**
	 * Create empty metadata.
	 */
	protected function createEmptyMetadata(DOMDocument $dom, DOMElement $article): void
	{
		$front = $dom->createElement('front');
		$article->appendChild($front);

		$articleMeta = $dom->createElement('article-meta');
		$front->appendChild($articleMeta);

		$titleGroup = $dom->createElement('title-group');
		$titleGroup->appendChild($dom->createElement('article-title'));
		$articleMeta->appendChild($titleGroup);

		$articleMeta->appendChild($dom->createElement('abstract'));
	}

	/**
	 * Get dependent file paths.
	 */
	public function getDependentFilePaths($submissionId, $fileId): array
	{
		$dependentFiles = Repo::submissionFile()->getCollector()
			->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$fileId])
			->filterBySubmissionIds([$submissionId])
			->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
			->includeDependentFiles()
			->getMany();

		$assetsFilePaths = [];

		foreach ($dependentFiles as $dFile) {
			$assetsFilePaths[$dFile->getOriginalFileName()] = $dFile->getFilePath();
		}

		return $assetsFilePaths;
	}
}
