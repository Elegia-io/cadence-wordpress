# AGENTS.md

Rules for working on this repository: the Cadence Connector WordPress plugin.

- `README.md` is the guide; its **Development** section covers what CI enforces and how a
  release ships.
- `run-tests.sh` runs the test suite in a container (there is no PHP on the host). CI runs
  the suite on each pull request.
