# Working on variation-import-guard

Before planning a feature, update or bug fix, read the [plugin roadmap](ROADMAP.md). Identify the relevant milestone, compatibility constraints and acceptance checks. Verify the current behavior in source and tests. Treat dated comparisons and proposed features as planning material.

- Keep changes focused on the requested work. Address urgent regressions and security fixes even when the roadmap does not list them.
- Preserve existing hooks, public APIs, saved data and upgrade behavior unless the requested change explicitly requires a migration.
- For fixes, add or update a regression check where practical. Run relevant repository tests and report any checks you could not run.
- In the pull request, link the relevant roadmap item or explain why the change falls outside the plan. Update the roadmap when priorities change or a milestone is verified. Keep planned, tested and released work distinct.
