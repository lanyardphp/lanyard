# Security

Please report a vulnerability privately, through GitHub's private vulnerability reporting on the monorepo: [`lanyardphp/lanyard`](https://github.com/lanyardphp/lanyard), Security, "Report a vulnerability". Not in an issue or a pull request. That covers every package, the server (`lanyardphp/server`) and the example app; the split repositories are read-only copies of the monorepo.

Fixes go into the newest 1.x minor version, as a patch release, for the packages and the server alike; an older minor version gets none, since moving to the newest keeps working with code that uses what [the public API](docs/public-api.md) lists. Private vulnerability reporting is turned on when the repositories go public.
