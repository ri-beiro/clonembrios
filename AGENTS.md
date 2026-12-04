# AGENTS.md

- Keep this repository a minimal plain PHP application.
- Keep workflow and Kustomize platform paths protected by `CODEOWNERS`.
- The catalog metadata and Kustomize image name are rendered by Backstage.
- Increment `kustomize/.platform-version` whenever changing the Kustomize
  baseline.
- Discover internal agent skills with:
  `npx skills add mbbr-devportal/platform-skills --list`.
- Install a selected skill for OpenCode, for example:
- The internal skills repository uses existing GitHub authentication; never add
  credentials or tokens to this repository.
