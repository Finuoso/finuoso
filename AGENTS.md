# AGENTS.md

Pointers for AI coding agents. There is deliberately no agent-only rulebook here: everything
an agent needs is in the docs a human contributor reads, so use your own tooling and start there.

- `CONTRIBUTING.md`: how to run Finuoso, test it and send a change.
- `docs/architecture.md`: the stack, the cross-cutting rules and an index of the per-surface
  rule files (`docs/*-rules.md`). Read the one for the surface you are changing **before**
  changing it. Each rule records a simpler implementation that was tried and failed.
- `docs/frontend-rules.md`: before touching anything under `resources/`, and in particular its
  Content-Security-Policy rule before writing any Alpine `x-` attribute.
- `docs/routes.md`: every page, its route and its controller.
- `docs/testing.md`: how to run the PHP and JavaScript suites and lint Blade templates.
