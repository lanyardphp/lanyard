# Security

Please report a vulnerability privately, through GitHub's private vulnerability reporting on the monorepo: [`lanyardphp/lanyard`](https://github.com/lanyardphp/lanyard), Security, "Report a vulnerability". Not in an issue or a pull request. That covers every package, the server (`lanyardphp/server`) and the example app; the split repositories are read-only copies of the monorepo.

Fixes go into the newest 0.x minor version, as a patch release, for the packages and the server alike; an older minor version gets none. Before 1.0.0 a minor version may break code that uses what [the public API](docs/public-api.md) lists, so taking a fix can mean moving to the newest minor version first, as its `UPGRADING.md` says. Private vulnerability reporting is turned on when the repositories go public.
