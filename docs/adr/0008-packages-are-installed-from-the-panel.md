# 8. Packages are installed from the panel

Date: 2026-12-28

Status: accepted (2026-12-28)

## Context

The published image contains no package, because the core names none. Alone it has no content types and no sources.
Whoever wants them builds an image of their own from a `composer.local.json`, and builds another one for every update.
gllHub should be one image for everybody, extended from its panel.

What is there today:

- **A package is already a Composer package.** It names its entry point in `extra.gllhub.package`, and the core finds it
  in the `installed.json` that Composer writes.
- **The panel shows the packages and saves their settings**, but cannot add or remove one.
- **The four official packages and `gllhub/contracts` are published nowhere.** They live in folders of two repositories.
- **The code of the image never changes while it runs**: OPcache does not look at the files again.
- **Three processes run the same code**: the web server, the queue and the scheduler.

### What Sossio decided before this proposal (2026-12-28)

- Packages are installed with Composer, from the interface. Whoever installs one answers for it, as with any Composer
  package.
- They are published on Packagist.

### Constraints that are not negotiable

- **The core names no package**, in its code, in its defaults or in the panel.
- **A failed installation leaves gllHub as it was.**
- **A package never changes the libraries of the core.**
- **What answers a browser cannot write code.**
- **Reading never writes**: opening the page installs nothing and records nothing.

## What was tried (2026-12-28)

On the published image, with MariaDB, Redis, the three processes, the four real packages and an imitation of Packagist.

| Case | Result |
|---|---|
| Install two packages; then all four, with two libraries from the real Packagist | in use after 1.3 and 3.1 seconds |
| Web server and queue after an installation | new code at once, no container restarted |
| Scheduler | new code at its next minute, no container restarted |
| A package that wants another version of a library of the core | Composer refuses it, the previous packages stay |
| Missing entry point, syntax error, missing interface, exception while loading | refused, the previous packages stay |
| Two of them again without a network | installed from Composer's cache in 0.6 seconds |
| The web server tries to write in the folder of the packages | refused, it is mounted read-only |
| Memory of the container that installs, at its highest | 82 MB |
| A broken package put in use by force | **every page that needs the packages answers 500** |

The last row is a defect of today's `PackageDiscovery`: a class that cannot be loaded is not caught.

## Options considered

### How a package gets in

| Option | Outcome | Why |
|---|---|---|
| **A. Composer, from the panel** | **Chosen by Sossio** | The packages stay as they are, and Composer checks that everything fits together |
| B. One image per package, run in a sandbox | Rejected for now | Isolates, but needs a program that runs the images and a protocol to talk to them |
| C. An image of its own for every instance, as today | Rejected | Every instance has to build and publish an image |
| D. Uploading a zip | Rejected | Nobody checks the versions, and there are no updates |

### Where they are published

| Option | Outcome | Why |
|---|---|---|
| **1. Packagist** | **Chosen by Sossio** | The usual place: others can find the packages and publish theirs. It wants one repository per package |
| 2. An index of our own | Rejected | No repository to split, but nobody finds it and it is one more thing to keep |

### Where Composer writes

| Option | Outcome | Why |
|---|---|---|
| **a. A folder of its own, with the core declared at its exact versions** | **Recommended** | Composer cannot touch the core. The image stays as it is, a release is small (1.4 MB with all four) and going back is a link |
| b. The core's own `vendor` | Rejected | An installation can change Laravel, and has to be redone inside three containers |

## The shape

### Publishing

- Each official package gets a **read-only repository** of its own, written only by the release of `gllhub-packages`.
  Development, issues and pull requests stay where they are.
- **One commit per release, without the history**: old commits would be copied for good into new public repositories,
  with the addresses of their authors.
- Each repository has a key that can write only there. Packagist reads them by itself through its GitHub hook.
- A package declares `"type": "gllhub-package"`, and a `LICENSE` file goes with it: today the license is only named.

### Installing

1. The page **System > Packages** searches Packagist, only among packages of that type. It shows name, description,
   repository, downloads and the version that would be installed.
2. The person confirms with their **password**. The page says that a package can read and change everything in gllHub.
3. The request is saved. The **scheduler** takes it within a minute, one at a time.
4. Composer installs in a **new folder**, with its scripts and plugins off. The libraries of the core count as already
   there, at their exact versions, and `gllhub/contracts` at the version it declares. Then a separate
   process loads the packages and runs the checks of the contract.
5. If everything passes, a link moves to the new folder in one step and the queue gets the signal to start again. If
   not, the folder is deleted and the page shows why. The previous folder is kept, to go back.

Updating and removing go the same way.

### Rules

1. **Nothing updates by itself.** The page says that a newer version exists; a person decides.
2. **Removing says what stops working**: how many contents and sources. Contents stay in the database and are not
   served until the package is back. A package that another one needs cannot be removed.
3. **The version shown is Composer's.** Today a package also writes it by hand in its manifest, and the two can differ.
4. **A package that cannot be loaded is refused with its reason**, like one that breaks the contract. It never takes a
   page down.

### After an update of gllHub

The wanted packages are in the database, so they are also in its backup. At start, `init` sees that the core has changed
and prepares the packages again before the other processes start, from Composer's cache if there is no network. A package
that does not fit the new core is left out, and the panel says why.

### Settings

| Setting | Meaning |
|---|---|
| `GLLHUB_PACKAGES_FROM_PANEL` | `false` closes installation from the panel; the page only reads |
| `GLLHUB_PACKAGES` | `off` starts gllHub without packages, to get back in when one breaks it |
| `GLLHUB_PACKAGE_REPOSITORIES` | other Composer repositories: private ones, or folders during development |

A command does what the page does, for those who close the panel or prepare an image. `composer.local.json` and its
plugin go away: two ways to install would have to agree.

## Trade-offs

- **No isolation.** A package reads the database, the credentials and the contents. This is accepted, and said on the page.
- **Whoever enters the panel can run code on the server**, because every account is an administrator. Before this decision
  they could not. The password asked again and the setting that closes the page lower the risk, they do not remove it.
- **Anyone can publish a package of that type.** The page shows who did, but nobody has reviewed it.
- **A page can take up to a minute to change**, in exchange for no additional process that is always on.
- **More repositories to look after**: one per package, even if nobody writes there by hand.

## Recommendation

Composer in a folder of its own, packages on Packagist, installation by the scheduler, one image for everybody.

## Decision

Accepted by Sossio on 2026-12-28 ("I accept"), with the recommended answers to the four open questions: the contract is
published too, the official packages share one version, the scheduler installs, `composer.local.json` goes away.

It covers the work and the trials on a development computer. Repositories, the Packagist account, pushes, pull requests
and releases each need a yes of their own.

## Consequences

- `gllhub/contracts` does not change. `Manifest::$version` stays, because the contract only grows, but the core stops
  reading it.
- The stack gets a volume for the packages: writable by `init` and by the scheduler, read-only for the others.
- An instance that has built its own image installs the same packages from the panel, then moves to the published one.
  Types and sources keep their names, so contents and sources stay valid.
- `CLAUDE.md`, the README and the development stack describe the new way.

## Phased plan

1. **Core, no visible change**: a package that cannot be loaded no longer takes the pages down.
2. **Publishing**: type, license, release and repositories; then Packagist. Every step that publishes needs Sossio's yes.
3. **Core**: the folder, the command, `init` and the three settings. Tests: every case of the table above, two requests at
   once, an update of the core that leaves a package out.
4. **Panel**: search, install, update, remove, with the outcome.
5. **Move**: `composer.local.json` goes away, and existing instances change image.

Not tried yet: the installation run by the scheduler, a cluster, the limits of GitHub for downloads without an account.

## Questions, answered as recommended (2026-12-28)

1. **Is `gllhub/contracts` published on Packagist too?** Recommended: yes. Installing does not need it, because the core
   already has it, but without it nobody can develop a package in a repository of their own.
2. **Do the official packages share one version?** Recommended: yes, released together. The alternative is a version each,
   with fewer empty updates and more releases to follow.
3. **Does the scheduler install?** Recommended: yes. The alternative is a service of its own: no wait of up to a minute,
   and one more process always on.
4. **Does `composer.local.json` go away?** Recommended: yes, replaced by the command and the setting of the repositories.

## Note of 2026-12-28: phases 1, 3, 4 and 5 are written

Tried on a development computer with the production image, a real Composer, MariaDB and Redis, and a stand-in for Packagist.
The scheduler installed, changed and removed packages, with no container restarted; the panel showed the outcome.

- An update of the core without a network kept every package, from Composer's cache. One with contract 2.0 left all of them
  out, each with its reason, and going back to the core of before brought them back.
- A lost volume was built again at the next start, and `GLLHUB_PACKAGES=off` started gllHub without packages.

Waiting for Sossio's confirmation:

1. **Installing without a version takes the newest that fits** and stays at it. The other packages do not change version,
   unless the new one needs it.
2. **A package that only came with another one has no buttons**: it goes away with the one that needs it.
3. **The search covers Packagist only.** A package from another place is installed by writing its name.
4. **Five attempts a minute** at the password.
5. **The release before the one in use is kept on disk, but no button goes back to it**: one installs the older version.

Not tried: a cluster, the real Packagist with packages of ours (none is published), the limits of GitHub for downloads
without an account.

Confirmed by merging the pull request that brought them, on 2026-12-28.

## Note of 2026-12-28: one repository for the packages, considered again

Before the first release Sossio weighed developing each package in its own repository, and decided to keep one.

- **For four**: Packagist needs them anyway, and there would be no copies, no keys and a version for each package.
- **Against, and decisive**: of the 12 pull requests that changed code, 10 touched two packages or more, nearly always
  `portfolio`, which declares the fields, and a source that fills them. Apart, each would take two pull requests and two
  releases, and a wrong field would show only after it is published.
- One repository with read-only copies is how Laravel, Symfony, Filament and Flysystem publish parts that change together.
  A repository for each package suits those that live on their own, such as the ones written by others.

It is worth weighing again if the packages stop changing together, or get different authors.
