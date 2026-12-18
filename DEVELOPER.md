# Developer Guide

This document describes how to set up your development environment to build and test the Valkey GLIDE PHP wrapper.

## Development Overview

The Valkey GLIDE PHP wrapper is implemented as a PHP extension written in C that interfaces with the Rust-based Glide core library. The PHP extension communicates with the core using:

1. Using the [protobuf](https://github.com/protocolbuffers/protobuf) protocol for message passing.
2. Using C FFI bindings to interface with the Rust core library compiled as a shared object.

The extension follows standard PHP extension development practices and uses the Zend API to expose Valkey GLIDE functionality to PHP applications.

**Important**: The PHP extension depends on the FFI (Foreign Function Interface) library located in the `valkey-glide/ffi` directory. This FFI library provides the bridge between the PHP extension and the Rust-based `valkey-glide/glide-core`. You must build the FFI library before attempting to build the PHP extension.

**Note**: We have used the interface and behaviour to be as similar to PHPRedis as possible for compatibility.

### Build from source

#### Prerequisites

Software Dependencies

- PHP development headers (`php-dev` or `php-devel`)
- PHP CLI
- git
- GCC
- make
- autotools (autoconf, automake, libtool)
- pkg-config
- protoc (protobuf compiler) >= v3.20.0
- protoc-c (`protobuf-c-compiler`) and the protobuf-c library (`libprotobuf-c-dev`)
- python3
- libffi headers (`libffi-dev` or `libffi-devel`)
- openssl
- openssl-dev
- rustup
- ziglang and zigbuild (for GNU Linux only)
- valkey (for testing)
- clang-format 18.x (for C linting)
- markdownlint-cli 0.44.x (for markdown linting)

### Valkey installation

See the [Valkey installation guide](https://valkey.io/topics/installation/) to install the Valkey server and CLI.

### Dependencies installation for Ubuntu

```bash
sudo apt update -y
sudo apt install -y php-dev php-cli git gcc make autotools-dev libtool pkg-config openssl libssl-dev unzip libprotobuf-c-dev libprotobuf-c1

# Install clang-format-18 and ensure clang-format points to it.
sudo apt install -y clang-format-18 nodejs npm
sudo update-alternatives --install /usr/bin/clang-format clang-format /usr/bin/clang-format-18 100
clang-format --version  # Version 18.x

# Install markdownlint-cli
npm install -g markdownlint-cli@0.44.0

# Install rust
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
# Check that the Rust compiler is installed
rustc --version
```

Continue with **Install protobuf compiler** and **Install `ziglang` and `zigbuild`** below.

### Dependencies installation for CentOS

```bash
sudo yum update -y
sudo yum install -y php-devel php-cli git gcc make autoconf automake libtool pkgconfig openssl openssl-devel unzip php-bcmath nodejs npm

# Install markdownlint-cli
npm install -g markdownlint-cli@0.44.0

# Install rust
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
# Check that the Rust compiler is installed
rustc --version
```

Continue with **Install protobuf compiler** and **Install `ziglang` and `zigbuild`** below.

### Dependencies installation for MacOS

```bash
brew update
brew install php@8.3 git gcc make autoconf automake libtool pkgconfig protobuf openssl protobuf-c composer node
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
# Check that the Rust compiler is installed
rustc --version

# Install clang-format-18 and update PATH to point to it.
brew install llvm@18
echo 'export PATH="/opt/homebrew/opt/llvm@18/bin:$PATH"' >> ~/.zshrc
source ~/.zshrc
clang-format --version  # Should show version 18.x

# Install markdownlint-cli
npm install -g markdownlint-cli@0.44.0
```

### Install protobuf compiler

To install protobuf for MacOS, run:

```bash
brew install protobuf
# Verify the Protobuf compiler installation
protoc --version

# If protoc is not found or does not work correctly, update the PATH
echo "export PATH=\"$(brew --prefix protobuf)/bin:\$PATH\"" >> /Users/$USER/.bash_profile
source /Users/$USER/.bash_profile
protoc --version
```

For the remaining systems, do the following:

```bash
PB_REL="https://github.com/protocolbuffers/protobuf/releases"
curl -LO $PB_REL/download/v3.20.3/protoc-3.20.3-linux-x86_64.zip
unzip protoc-3.20.3-linux-x86_64.zip -d $HOME/.local
export PATH="$PATH:$HOME/.local/bin"
# Check that the protobuf compiler is installed. A minimum version of 3.20.0 is required.
protoc --version
```

### Install `ziglang` and `zigbuild`

```bash
pip3 install ziglang
cargo install --locked cargo-zigbuild
```

#### Supported platforms

CI checks these platforms. PHP versions are those in `.github/json_matrices/supported-languages-versions.json`
(currently 8.2 to 8.6).

| Platform                 | Build and tests | PIE and PECL install from source | `pie install` of the latest release |
| :----------------------- | :-------------: | :------------------------------: | :---------------------------------: |
| Ubuntu 24.04 x86_64      |   PR, nightly   |           PR, nightly            |               nightly               |
| Ubuntu 24.04 aarch64     |     nightly     |             nightly              |               nightly               |
| Ubuntu 26.04 x86_64      |                 |                                  |               nightly               |
| macOS 15 arm64 (Silicon) |     nightly     |             nightly              |               nightly               |

The release install runs on the oldest and newest PHP version the release supports. Other Linux distributions may
work; [validate an install in a container](#validating-an-install-in-a-container)
before relying on one.

#### Installing from Packagist

You can use pie to install the extension from the Packagist repository.
See: <https://packagist.org/packages/valkey-io/valkey-glide-php>

Before starting this step, make sure you've installed all dependencies above.

Additionally, you will need to install the pie tool.

On Linux, you can download pie with curl. eg:

```bash
curl -L https://github.com/php/pie/releases/latest/download/pie.phar -o pie
chmod +x pie
sudo mv pie /usr/local/bin/pie
export PATH="$PATH:/usr/local/bin"
```

On MacOS, install with Homebrew:

```bash
brew install pie
```

To install the Valkey Glide extension, simply use the pie command:

```bash
# VERSION can be set to any release tag or branch at https://github.com/valkey-io/valkey-glide-php.git
export VERSION=1.0.0
pie install valkey-io/valkey-glide-php:$VERSION
```

#### Installing from PECL

You can install the extension using PECL from GitHub releases:

```bash
# Install from a specific release
pecl install https://github.com/valkey-io/valkey-glide-php/releases/download/v1.0.0/valkey_glide-1.0.0.tgz

# Or download and install manually
wget https://github.com/valkey-io/valkey-glide-php/releases/download/v1.0.0/valkey_glide-1.0.0.tgz
pecl install valkey_glide-1.0.0.tgz
```

After installation, add the extension to your php.ini:

```ini
extension=valkey_glide
```

Verify the installation:

```bash
php -m | grep valkey_glide
php -r "if (extension_loaded('valkey_glide')) echo 'SUCCESS: Extension loaded!'; else echo 'ERROR: Extension not loaded';"
```

#### Validating an install in a container

To check that `pie install` builds and loads the extension on a Linux distribution you don't run, use Docker. This
installs a released version on Ubuntu 24.04; change the image (for example `ubuntu:26.04`) or `VERSION` as needed:

<!-- validate-pie-install:start -->
```bash
docker run --rm -e VERSION=1.3.0 ubuntu:24.04 bash -euxc '
  export DEBIAN_FRONTEND=noninteractive
  apt-get update
  apt-get install -y --no-install-recommends ca-certificates curl git unzip gcc make autoconf automake libtool \
    pkg-config libssl-dev libffi-dev protobuf-compiler protobuf-c-compiler libprotobuf-c-dev python3 php-cli php-dev
  curl --proto "=https" --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y --profile minimal
  . "$HOME/.cargo/env"
  cargo install --locked cbindgen
  curl -fsSL https://github.com/php/pie/releases/latest/download/pie.phar -o /usr/local/bin/pie
  chmod +x /usr/local/bin/pie
  pie install --no-interaction "valkey-io/valkey-glide-php:$VERSION"
  php -r "exit(extension_loaded(\"valkey_glide\") ? 0 : 1);"
  php -r "echo phpversion(\"valkey_glide\"), PHP_EOL;"
'
```
<!-- validate-pie-install:end -->

The build compiles the Rust core, so it takes several minutes. On Apple silicon, Docker runs the arm64 image natively.

#### Steps for building and installing from source

Before starting this step, make sure you've installed all software requirements.

1. Clone the repository:

    ```bash
    VERSION=2.0.0 # You can modify this to other released version or set it to "main" to get the unstable branch
    git clone --recurse-submodules --branch ${VERSION} https://github.com/valkey-io/valkey-glide-php.git
    cd valkey-glide-php
    ```

1a. Initialize submodules (if not cloned with --recurse-submodules):

    ```bash
    git submodule update --init --recursive
    ```

2. Build the FFI library (required dependency):

    ```bash
    # Build the FFI library that the PHP extension depends on
    python3 utils/patch_proto_and_rust.py
    cd valkey-glide/ffi
    cargo build --release --locked
    cd ../../
    ```

    `make` builds the FFI library only when `valkey-glide/ffi/target/release/libglide_ffi.a` is missing, and does not run the patch script. After pulling a change to `utils/patch_proto_and_rust.py` or to the `valkey-glide` submodule, repeat this whole step so the library includes the change.

3. Prepare the build environment:

    ```bash
    # Initialize the extension build system
    phpize
    ```

    **Note for macOS users**: phpize on macOS (Homebrew) has a bug where it creates files with read-only permissions, causing permission errors on subsequent runs. If you encounter permission errors, fix them with:
    ```bash
    find build -type f -exec chmod u+w {} \;
    chmod u+w run-tests.php configure config.h.in 2>/dev/null || true
    ```

4. Configure the build:

    ```bash
    # Configure with Valkey Glide support enabled
    ./configure --enable-valkey-glide
    ```

5. Build the extension:

    ```bash
    # Pre-build step to prepare modules
    make build-modules-pre
    
    # Build the extension
    make
    ```

6. Install the extension:

    ```bash
    # Install to PHP extensions directory
    make install
    ```

7. Enable the extension:

    Add the following line to your `php.ini` file:
    ```ini
    extension=valkey_glide
    ```

    You can find the php.ini file location with "php --ini"

8. Verify installation:

    ```bash
    # Check if the extension is loaded
    php -m | grep valkey_glide
    
    # Get extension information
    php --ri valkey_glide
    ```

### Test

To run unit tests, use:

```bash
protoc --proto_path=./valkey-glide/glide-core/src/protobuf --php_out=./tests/ ./valkey-glide/glide-core/src/protobuf/connection_request.proto
composer install --no-interaction --prefer-dist --optimize-autoloader
make install
cd tests
./start_valkey_with_replicas.sh 
./create-valkey-cluster.sh 
php -n -d extension=../modules/valkey_glide.so TestValkeyGlide.php

```

### DNS Tests

To run [standalone](tests/ValkeyGlideDnsTest.php) and [cluster](tests/ValkeyGlideClusterDnsTest.php) DNS tests locally:

1. Add the following entries to your hosts file:
    - Linux/macOS: `/etc/hosts`
    - Windows: `C:\Windows\System32\drivers\etc\hosts`

    ```text
    127.0.0.1 valkey.glide.test.tls.com
    127.0.0.1 valkey.glide.test.no_tls.com
    ::1 valkey.glide.test.tls.com
    ::1 valkey.glide.test.no_tls.com
    ```

2. Set the environment variable:

    ```bash
    export VALKEY_GLIDE_DNS_TESTS_ENABLED=1
    ```

### Linters

Development on the PHP wrapper involves changes in both C and PHP code. We have comprehensive linting infrastructure to ensure code quality and consistency. All linting checks are automatically run in our GitHub Actions CI pipeline.

- `clang-format` - C code formatting with Google-based style. Configured by `.clang-format`.
- `phpcs` (PHP_CodeSniffer) - enforces PHP code standards. Configured by `phpcs.xml`.
- `phpcbf` (PHP Code Beautifier and Fixer) - corrects PHP code standards. Configured by `phpcs.xml`.
- `markdownlint` - enforces Markdown formatting and style standards. Configured by `.markdownlint.json`.

#### Running Linters

```bash
# All linters
./lint.sh            # Check
./lint.sh --fix      # Fix

# C code only
./lint-c.sh          # Check
./lint-c.sh --fix    # Fix

# PHP code only
./lint-php.sh        # Check
./lint-php.sh --fix  # Fix

# Markdown only
./lint-md.sh         # Check
./lint-md.sh --fix   # Fix
```

#### Git Hooks

Install the pre-commit hook to automatically run linters before each commit:

```bash
./git_hooks/install-git-hooks.sh
```

#### IDE Integration

VSCode is configured to automatically use the project's linting tools:

- Real-time PHP and C code linting
- Format on save for both languages
- Integration with project-specific linting configurations
- Extensions recommended: PHP, C/C++, phpcs, phpstan, clangd

### Extension Development Guidelines

#### PHP Extension Conventions

When adding new functionality to the PHP extension:

1. **Function Naming**: Use `valkey_glide_` prefix for internal functions
2. **Memory Management**: Always use `emalloc`/`efree` for request-scoped memory
3. **Error Handling**: Use PHP's exception system via `zend_throw_exception`
4. **Parameter Parsing**: Use `ZEND_PARSE_PARAMETERS_START` macros
5. **Return Values**: Use appropriate `RETURN_*` macros
6. **Key Prefix**: A command that takes keys must list its key positions in `mark_keys()` in
   `valkey_glide_prefix.c`, or `OPT_PREFIX` silently skips them (EVAL, EVALSHA and FCALL keys are
   prefixed in `valkey_glide_script_commands.c` instead). Add a call to the method in
   `prefixKeyCalls()` in `tests/ValkeyGlidePrefixCheckTrait.php` (`prefixJsonKeyCalls()` for JSON
   methods); `testPrefixAppliedToEveryKeyCommand` and `testPrefixAppliedToEveryJsonCommand` then check
   that every key it sends carries the prefix. A method that takes no key goes in
   `prefixKeylessMethods()`, and one the ACL-based check cannot run goes in `prefixUncheckedMethods()`
   with the reason. `testPrefixCommandListIsComplete` fails for a public method in none of these lists.

## Community and Feedback

We encourage you to join our community to support, share feedback, and ask questions. You can approach us for anything on our Valkey Slack: [Join Valkey Slack](https://join.slack.com/t/valkey-oss-developer/shared_invite/zt-2nxs51chx-EB9hu9Qdch3GMfRcztTSkQ).
