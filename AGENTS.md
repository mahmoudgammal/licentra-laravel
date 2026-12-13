# Repository workflow

- Keep `main` as the only long-lived branch and the target of every pull request.
- Use one short-lived branch per change. Reuse the existing branch for updates to the same pull request.
- Name branches after the work in lowercase with hyphens, for example `fix/refund-retry`, `feature/license-events` or `docs/installation`.
- Never include AI, assistant, agent, model or tool names in a branch name or prefix. This rule overrides client-generated naming defaults.
- Submit changes through a pull request. Wait for checks to pass and resolve review conversations before merging into `main`.
- After merging, sync local `main`, verify the merge and delete the temporary branch locally and on GitHub. Preserve unmerged work.
- Keep releases and production deployments separate from merges.
