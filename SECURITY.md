# Security policy

## Supported versions

Fixes land in the latest release of the newest major version only.

## Reporting a vulnerability

Report it privately through GitHub: open the repository's **Security** tab and choose
**Report a vulnerability**. Please do not open a public issue, pull request or discussion for it.

Describe what is affected, the versions you checked and how to reproduce it. You will get an
answer once the report has been looked at, and the fix is released with an advisory crediting you,
unless you ask not to be named.

## Scope

The package runs inside a project's development tooling, so the reports that matter most are:

- a pipeline or git hook running a command that neither the project nor an installed package
  declares;
- `doctor`, the pipelines or the hooks writing outside the project;
- the `commit-msg` hook letting through a message it documents as refused.

A check that is stricter than you would like, or a behaviour the package does not document, is not a
vulnerability: open an ordinary issue for it.
