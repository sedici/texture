# Texture Editor Plugin for OJS

Edits JATS XML in the browser, inside the OJS workflow, with the [Texture](https://github.com/substance/texture) editor.

This is the SEDICI fork of [pkp/texture](https://github.com/pkp/texture), based on its `stable-3_5_0` branch. It adds:

- Editing the JATS XML of the publication, one language at a time, including translations.
- *Edit with Texture* in the submission, review and copyediting stages, not only in production.
- More reference types and fields.
- Images that are displayed in the editor and can be uploaded from it.
- Alternative text for images, and epigraphs.
- Formulas in MathML are kept when the file is saved.
- Error messages when a change could not be saved.

## Compatibility

| OJS | Branch |
|---|---|
| 3.5 | `migrate-to-3-5` |
| 3.4 | `stable-3_4_0` |
| 3.3 | `stable-3_3_0` |

The rest of this document describes the OJS 3.5 version.

## Installation

From the OJS root directory:

```bash
git clone -b migrate-to-3-5 https://github.com/sedici/texture.git plugins/generic/texture
php lib/pkp/tools/installPluginVersion.php plugins/generic/texture/version.xml
```

Then enable **Texture Editor Plugin** in *Settings > Website > Plugins*. The compiled JavaScript is included in the repository.

## Usage

### JATS XML of the publication

1. Upload a file in *Publication > JATS XML*, or create it with [docxConverter](https://github.com/sedici/docxConverter).
2. In that tab, choose **Edit with Texture** for the language you want to edit.
3. Save in the editor. Each save creates a new revision of the file.

The JATS XML that OJS generates from the metadata cannot be edited: upload or convert a file first. Published or scheduled versions open but cannot be saved: create a new version to edit them.

### Other XML files

Upload a JATS XML file to any file list of the workflow and choose **Edit with Texture** in its `⋯` menu. If you publish that file as a galley, upload its images again as dependent files of the galley.

## Supported content

Sections, paragraphs, lists, figures, tables, block quotes, code, supplementary files and formulas can be edited. Formulas are edited in TeX. A formula that only has MathML or an image appears as `[MathML]` or `[IMG]`; it is kept as it was unless you replace that text with TeX.

These JATS elements are not supported: `ack`, `address`, `array`, `boxed-text`, `chem-struct-wrap`, `def-list`, `disp-formula-group`, `media`, `related-article`, `related-object`, `sig-block`, `speech`, `statement`, `table-wrap-group`, `verse-group` and `x`.

## Documentation

- [How the JATS XML of the publication is edited, and the plugin's endpoints](docs/jats-editing.md)
- [Texture handbook](docs/Texture_Handbook.pdf) (beta, by PKP)

## Development

Run this after changing `resources/js`:

```bash
npm install
npm run build
```

The editor itself is `texture/texture.js`, which is not part of that build. `php tests/formulas.php` checks that formulas survive a round trip through the editor format.

## Part of SUMARC

[SUMARC](https://portalderevistas.unlp.edu.ar/sumarc) is the set of OJS plugins that [PREBI-SEDICI](https://prebi-sedici.unlp.edu.ar/) (Universidad Nacional de La Plata) uses to publish articles from a single JATS XML file. In OJS 3.5 that file is the JATS XML of the publication, and every plugin reads or writes it.

| Plugin | Role |
|---|---|
| [docxConverter](https://github.com/sedici/docxConverter) | Converts the DOCX of a submission to JATS XML |
| **texture** (this repository) | Edits the JATS XML in the browser |
| [XMLMetadataBuilder](https://github.com/sedici/XMLMetadataBuilder) | Writes the OJS metadata into the JATS XML |
| [JATSParserPlugin](https://github.com/sedici/JATSParserPlugin) | Produces the HTML, PDF and EPUB versions |
| scieloAdapter | Exports packages for SciELO (repository not public) |

## Support

Report problems of this fork in its [issue tracker](https://github.com/sedici/texture/issues).

## Credits and license

The plugin was created by the [Public Knowledge Project](https://pkp.sfu.ca/) and the editor by [Substance](https://github.com/substance). This fork is maintained by PREBI-SEDICI, Universidad Nacional de La Plata.

Distributed under the GNU GPL v3. See [LICENSE](LICENSE).
