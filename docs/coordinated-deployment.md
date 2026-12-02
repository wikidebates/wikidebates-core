# Coordinated deployment

The farm pins an exact Core commit in `extensions/Wikidebates`.
The deployment coordinator prepares a Farm draft pull request while Core CI
runs, so the existing integration checks can execute in parallel.

- During the pilot, apply `deployment-pilot` to a non-draft Core pull request
  whose branch includes the current `main`.
- Check that `farm-preflight` succeeds and the linked Farm pull request remains
  a draft with `deployment-ready` pending before merging Core.
- Use **Create a merge commit** to preserve the tested candidate SHA and tree.
- In pilot mode the Farm draft must remain a draft even after Core is merged.
  The coordinator verifies the actual merge before reporting `deployment-ready`.
- Do not change mandatory rules or enable automatic releases until the pilot
  succeeds. The existing server deployment remains `git pull` from Farm.

See the [Farm coordinator documentation](https://github.com/wikidebates/wikidebates-mediawiki-farm/blob/main/docs/coordinated-deployment.md)
for installation, exact-revision validation, and recovery procedures.
