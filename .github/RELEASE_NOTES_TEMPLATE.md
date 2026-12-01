<!--
Patch record of a release. Pushing a tag vX.Y.Z on a commit of production runs
.github/workflows/release-draft.yml, which runs the tests and creates the release as a
draft with generated notes and this template, with vX.Y.Z replaced by the tag.

To create the draft by hand instead:

  gh release create vX.Y.Z --draft --generate-notes --notes-file .github/RELEASE_NOTES_TEMPLATE.md

Fill in the fields below, then publish the release. Add the deploy date once the
release is running in production.
-->

## Patch record

- Release tag: vX.Y.Z
- Deployed to production: YYYY-MM-DD
- Components updated: list them here. A grouped Dependabot pull request shows only its group name under "Dependency updates", so copy the packages from its description.
- CVEs and advisories addressed: none
