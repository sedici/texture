# Editing the JATS XML of the publication

The *JATS XML* tab of the publication (*Workflow > Publication > JATS XML*) shows, above the OJS component, one **Edit with Texture** button per language present in the file: the main article (`xml:lang` of `<article>`) and each translation sub-article. The buttons read the file and its languages from the OJS API (`submissions/{id}/publications/{publicationId}/jats`). If the JATS shown is the one OJS generates from the metadata, there is nothing to edit and a notice is shown instead.

* **Main article:** Texture edits `/article/body` and `/article/back`. The `front` and the sub-articles are kept.
* **Translation (`lang=xx`):** Texture edits the `body` of the sub-article. So that citations resolve, the editable document has a single reference list with the references of the main article plus the sub-article's own references, and the rest of the sub-article's `back`. When saving, the references of the main article are **not** written back (they are edited from the main article); references created in the translation stay in the `back` of the sub-article.
* Saving replaces the edited parts **in place** (the order front/body/back/sub-articles is kept) and stores a new revision of the same submission file (`Repo::submissionFile()->edit()` with a new file), so the file id, its images and the revision history are kept. Ids of the edited part that collide with ids of the rest of the file are renumbered (`fig1` → `fig7`) and its `rid` attributes are rewritten.
* Images are dependent files of the JATS. Images uploaded in a translation are named `{lang}-{name}` (and the `xlink:href` is rewritten). Deleting an image in Texture keeps the file if another part of the document still uses it.
* The JATS is edited in the publication it belongs to (not always the latest one) and access is checked against the production stage. The JATS of a **published or scheduled** publication can be opened but not saved (HTTP 403): create a new version to edit it. The editor shows a notice when it opens such a version.
* Saving: the editor shows whether the changes were saved. When saving fails (version published or scheduled, server error, no connection) the message of the server stays visible above the editor, the changes stay pending (the save button is still active, to try again) and the browser asks before closing the tab.
* Texture does not call the metadata enricher: it reacts to the file change by itself.

## Endpoints

All endpoints require parameters: `submissionId` (int), `submissionFileId` (int, the XML file) and `stageId` (int; for the JATS of a publication the production stage is always used). `editor` and `json` accept `lang` (two-letter code): absent or equal to the language of the publication edits the main article, otherwise the translation sub-article with that `xml:lang`.

| Method | Endpoint | Description | Extra Params |
|--------|----------|-------------|--------------|
| GET | `/texture/editor` | Texture editor page | `lang` |
| GET | `/texture/json` | Get DAR file (JSON) | `lang` |
| PUT | `/texture/json` | Update DAR file, or upload an image | `lang`; payload: DAR archive or `media` |
| DELETE | `/texture/json` | Delete an image (dependent file) | `lang`; payload: `fileName` |
| GET | `/texture/media` | Get media file | `assocId` (XML submission file id), `fileId` (int) |

PUT and DELETE on the JATS of a published or scheduled publication return 403.

