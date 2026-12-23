<?php
/**
 * Formulas that Texture does not support are kept when the document is saved. Usage: php tests/formulas.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
foreach (['XMLAmpersandEscaper', 'DAR'] as $class) {
	if (is_file(__DIR__ . "/../classes/$class.php")) {
		require_once __DIR__ . "/../classes/$class.php";
	}
}
$class = (new ReflectionClass(preg_match('/^namespace (.+);/m', file_get_contents(__DIR__ . '/../classes/DAR.php'), $matches) ? $matches[1] . '\\DAR' : 'DAR'));
$dar = $class->newInstanceWithoutConstructor();
$failed = 0;
$check = function (string $name, bool $ok) use (&$failed) {
	echo($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
	$failed += $ok ? 0 : 1;
};

$body = '<body><p>a <inline-formula><mml:math><mml:mi>x</mml:mi></mml:math></inline-formula> b <inline-formula><tex-math>y</tex-math></inline-formula></p>'
	. '<disp-formula id="eq1" content-type="math/mathml"><label>(1)</label><alternatives><mml:math><mml:mi>z</mml:mi></mml:math><tex-math>z</tex-math></alternatives></disp-formula>'
	. '<disp-formula><graphic xlink:href="f.png"/></disp-formula></body>';
$article = '<?xml version="1.0"?><article xmlns:mml="http://www.w3.org/1998/Math/MathML" xmlns:xlink="http://www.w3.org/1999/xlink" xml:lang="es"><front/>' . $body
	. '<sub-article article-type="translation" xml:lang="en" id="s1"><front-stub/>' . str_replace('eq1', 'eq2', $body) . '</sub-article></article>';

foreach (['es' => '/article/body', 'en' => '//sub-article/body'] as $lang => $path) {
	$editable = $dar->createManuscript($article, $lang);
	$dom = new DOMDocument();
	$dom->loadXML($editable);
	$xpath = new DOMXPath($dom);
	$check("$lang: every formula has its own TeX", (int) $xpath->evaluate('count(//tex-math)') === 4 && !$xpath->query('//alternatives | //*[local-name()="math"] | //graphic')->length);
	$check("$lang: supported content-type", !$xpath->query('//*[@content-type="math/mathml"]')->length);

	// Two savings in a row, as in a session of the editor; the first formula is deleted before the second one
	$saved = $dar->mergeManuscript($article, $editable, $lang);
	$first = $xpath->query('//inline-formula')->item(0);
	$first->parentNode->removeChild($first);
	$xpath->query('//tex-math[.="z"]')->item(0)->nodeValue = 'z^2';
	$saved2 = $dar->mergeManuscript($saved, $dom->saveXML(), $lang);
	$result = function (string $xml) use ($path) {
		$document = new DOMDocument();
		$document->loadXML($xml);
		$xpath = new DOMXPath($document);
		return fn (string $query) => (int) $xpath->evaluate("count($path$query)");
	};
	$count = $result($saved);
	$check("$lang: unchanged formulas are kept", $count('//*[local-name()="math"]') === 2 && $count('//alternatives') === 1 && $count('//graphic') === 1 && $count('//tex-math') === 2);
	$count = $result($saved2);
	$check("$lang: a deleted formula does not come back", $count('//inline-formula') === 1);
	$check("$lang: an edited formula has only the new TeX", $count('//disp-formula[tex-math="z^2"][not(alternatives)]') === 1);
	$check("$lang: the image is still there", $count('//disp-formula/graphic') === 1);
}
exit($failed ? 1 : 0);
