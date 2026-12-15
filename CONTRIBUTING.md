# Contributing Guidelines

Thank you for your interest in contributing to our project. Whether it's a bug report, new feature, correction, or additional
documentation, we greatly value feedback and contributions from our community.

Please read through this document before submitting any issues or pull requests to ensure we have all the necessary
information to effectively respond to your bug report or contribution.

## Reporting Bugs/Feature Requests

We welcome you to use the GitHub issue tracker to report bugs or suggest features.

When filing an issue, please check existing open, or recently closed, issues to make sure somebody else hasn't already
reported the issue. Please try to include as much information as you can.

## Contributing via Pull Requests

Contributions via pull requests are much appreciated. Before sending us a pull request, please ensure that:

1. You are working against the latest source on the *main* branch.
2. You check existing open, and recently merged, pull requests to make sure someone else hasn't addressed the problem already.
3. You open an issue to discuss any significant changes before starting the work - we would hate for your time to be wasted.

To send us a pull request, please:

1. Fork the repository.
2. Modify the source; please focus on the specific change you are contributing. If you also reformat all the code, it will be hard for us to focus on your change.
3. Ensure local tests pass.
4. Commit to your fork using clear commit messages, merge or squash commits as necessary.
5. Send us a pull request, answering any default questions in the pull request interface.
6. Pay attention to any automated CI failures reported in the pull request, and stay involved in the conversation.

GitHub provides additional document on [forking a repository](https://help.github.com/articles/fork-a-repo/) and
[creating a pull request](https://help.github.com/articles/creating-a-pull-request/).

## Commit and PR titles

Commit messages and PR titles use `<type>(<scope>): <description>` with a lowercase type. The PR title is checked, and
release notes are drafted from it: `feat`, `fix`, `perf`, `revert` and breaking changes get an entry, and the other types
are left out. The scope is optional; leave it off for changes that span several areas. This
repository only contains the PHP client, so do not use `php` as a scope. The scope list and this rule are conventions
of this repository: the title check accepts any scope, or none.

Types: `feat`, `fix`, `perf`, `refactor`, `docs`, `test`, `build`, `ci`, `chore`, `revert`, `style`

Scopes:

| Scope | Covers |
| --- | --- |
| `connection` | Constructors, configuration, TLS, reconnect |
| `auth` | IAM credential provider, passwords, mTLS |
| `cluster` | `ValkeyGlideCluster`, routing, cluster scan |
| `batch` | multi/pipeline/exec |
| `pubsub` | Subscribe, publish, introspection |
| `search` | `FT.*` commands |
| `json` | JSON commands |
| `string` | String commands |
| `hash` | Hash commands |
| `list` | List commands |
| `set` | Set commands |
| `zset` | Sorted set commands |
| `geo` | Geo commands |
| `stream` | Stream commands |
| `expire` | Expiry and TTL commands |
| `script` | Scripts and functions |
| `observability` | Logger and OpenTelemetry |
| `packaging` | PIE, PECL, `package.xml`, `composer.json` |

No scope repeats a type, so use the type for the kind of change and the scope for the area. For example,
`docs(cluster): ...` or `build(packaging): ...`. Issue titles use the same format and the issue templates
start with a suggested type: change it if another type fits better (for example `perf` or `refactor` instead of
`chore` on a task). Dependabot titles keep the prefixes set in `.github/dependabot.yml` (`ci(deps): ...` for GitHub
Actions, `deps` and `deps-dev` for Composer). They carry the `dependencies` label, which the title check skips, so
they are not violations. Bump the `valkey-glide` submodule with `chore(deps): ...`.

## Finding contributions to work on

Looking at the existing issues is a great way to find something to contribute on. As our projects, by default, use the default GitHub issue labels (enhancement/bug/duplicate/help wanted/invalid/question/wontfix), looking at any 'help wanted' issues is a great place to start.

## Developer Guides

- [Java](./java/DEVELOPER.md)
- [Node](./node/DEVELOPER.md)
- [Python](./python/DEVELOPER.md)

## Code of Conduct

This project has adopted the [Amazon Open Source Code of Conduct](https://aws.github.io/code-of-conduct).
For more information see the [Code of Conduct FAQ](https://aws.github.io/code-of-conduct-faq) or contact
<opensource-codeofconduct@amazon.com> with any additional questions or comments.

## Security issue notifications

See [SECURITY.md](./SECURITY.md)

## Licensing

See the [LICENSE](LICENSE) file for our project's licensing. We will ask you to confirm the licensing of your contribution.

## Community Support and Feedback

We encourage you to join our community to support, share feedback, and ask questions. You can approach us for anything on our Valkey Slack: [Join Valkey Slack](https://join.slack.com/t/valkey-oss-developer/shared_invite/zt-2nxs51chx-EB9hu9Qdch3GMfRcztTSkQ).
