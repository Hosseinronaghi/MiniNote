# Release checklist — 1.4.0

- [ ] `VERSION` matches the GitHub release tag.
- [ ] Run PHP syntax checks.
- [ ] Run JavaScript syntax checks.
- [ ] Confirm no `.sqlite`, `.db`, backup ZIP, real uploads, logs or secrets are tracked.
- [ ] Search source/docs for production domains, usernames, absolute hosting paths and access tokens.
- [ ] Test upgrade against a copy of a 1.3.x database.
- [ ] Test login, project/template/checklist sync, mobile reorder, media/voice, Public and Share routes.
- [ ] Test backup creation/download on hosting with ZipArchive.
- [ ] Confirm HTTPS and private storage checks are green.
- [ ] Choose and add the intended `LICENSE` before public open-source publication.
