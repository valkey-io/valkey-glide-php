# Platform-specific configuration
ifeq ($(shell uname),Darwin)
    # Override libtool's flat namespace with two-level namespace on macOS
    # Add to VALKEY_GLIDE_SHARED_LIBADD to avoid triggering libtool regeneration
    VALKEY_GLIDE_SHARED_LIBADD += -Wl,-twolevel_namespace -Wl,-undefined,dynamic_lookup
else
    # Linux - config.m4 handles FFI library, just add protobuf-c
    VALKEY_GLIDE_SHARED_LIBADD += -lprotobuf-c
endif
INCLUDES += -Iinclude -I.
PROTOC = protoc
PROTOC_C_PLUGIN := protoc-c
PROTO_SRC_DIR = valkey-glide/glide-core/src/protobuf
GEN_INCLUDE_DIR = include/glide
GEN_SRC_DIR = src
CFLAGS += -Werror

# Clean up libtool backup files
clean-local:
	@rm -f libtool.bak

# Force header generation before any compilation
$(shared_objects_valkey_glide): include/glide_bindings.h cluster_scan_cursor_arginfo.h valkey_glide_arginfo.h valkey_glide_cluster_arginfo.h valkey_glide_monitor_arginfo.h logger_arginfo.h src/client_constructor_mock_arginfo.h valkey-glide/ffi/target/release/libglide_ffi.a

# Ensure protobuf files exist before compiling object files that need them
src/command_request.lo src/connection_request.lo src/response.lo: include/glide_bindings.h

# Backward compatibility alias
build-modules-pre: include/glide_bindings.h cluster_scan_cursor_arginfo.h valkey_glide_arginfo.h valkey_glide_cluster_arginfo.h valkey_glide_monitor_arginfo.h logger_arginfo.h src/client_constructor_mock_arginfo.h valkey-glide/ffi/target/release/libglide_ffi.a

# Debug what files exist
debug-files:
	@echo "=== DEBUG: Checking what files exist ==="
	@echo "include/glide_bindings.h exists: $$([ -f include/glide_bindings.h ] && echo YES || echo NO)"
	@echo "src/command_request.pb-c.c exists: $$([ -f src/command_request.pb-c.c ] && echo YES || echo NO)"
	@echo "src/command_request.pb-c.h exists: $$([ -f src/command_request.pb-c.h ] && echo YES || echo NO)"
	@echo "valkey-glide/glide-core/src/protobuf exists: $$([ -d valkey-glide/glide-core/src/protobuf ] && echo YES || echo NO)"
	@if [ -d valkey-glide/glide-core/src/protobuf ]; then \
		echo "Protobuf files in submodule:"; \
		ls -la valkey-glide/glide-core/src/protobuf/*.proto 2>/dev/null || echo "No .proto files found"; \
	fi
	@echo "Generated protobuf files in src/:"; \
	ls -la src/*.pb-c.* 2>/dev/null || echo "No generated protobuf files found"

# For PECL builds (no .git directory), make protobuf files depend on submodules being ready
# For Git builds, assume submodules are already there
ifeq ($(wildcard .git),)
src/%.pb-c.c: ensure-submodules
	@echo "PECL build: Protobuf file $@ depends on submodules being ready"

src/%.pb-c.h: ensure-submodules
	@echo "PECL build: Protobuf header $@ depends on submodules being ready"
endif

# Arginfo header dependencies. build/gen_stub.php downloads PHP-Parser on first use, and a process
# started meanwhile finds the half-extracted directory. When a header is out of date and the parser is
# missing, arginfo-parser installs it once, before any generator starts. Current headers need nothing.
ARGINFO_STUBS = cluster_scan_cursor.stub.php valkey_glide.stub.php valkey_glide_cluster.stub.php valkey_glide_monitor.stub.php logger.stub.php src/client_constructor_mock.stub.php
.PHONY: arginfo-parser
arginfo-parser:
	@ls -d $(top_srcdir)/build/PHP-Parser-*/lib >/dev/null 2>&1 && exit 0; \
	for s in $(ARGINFO_STUBS); do \
		h=$${s%.stub.php}_arginfo.h; \
		if [ ! -e $$h ] || [ $$s -nt $$h ]; then \
			php -f $(top_srcdir)/build/gen_stub.php -- -f cluster_scan_cursor.stub.php; exit $$?; \
		fi; \
	done

cluster_scan_cursor_arginfo.h: cluster_scan_cursor.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php cluster_scan_cursor.stub.php


valkey_glide_arginfo.h: valkey_glide.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php valkey_glide.stub.php


valkey_glide_cluster_arginfo.h: valkey_glide_cluster.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php valkey_glide_cluster.stub.php


valkey_glide_monitor_arginfo.h: valkey_glide_monitor.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php valkey_glide_monitor.stub.php


logger_arginfo.h: logger.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php logger.stub.php


src/client_constructor_mock_arginfo.h: src/client_constructor_mock.stub.php | arginfo-parser
	@php -f $(top_srcdir)/build/gen_stub.php src/client_constructor_mock.stub.php

GLIDE_NAME = GlidePHP
GLIDE_VERSION ?= $(shell grep -o '\#define VALKEY_GLIDE_PHP_VERSION "[^"]*"' common.h | sed 's/.*"\([^"]*\)"/\1/')

valkey-glide/ffi/target/release/libglide_ffi.a: ensure-submodules
	@echo "=== BUILDING FFI LIBRARY ==="
	@if [ ! -f valkey-glide/ffi/target/release/libglide_ffi.a ]; then \
		echo "FFI library not found, building with cargo"; \
		if command -v sccache >/dev/null 2>&1; then \
			export RUSTC_WRAPPER=sccache; \
			echo "Using sccache for Rust compilation"; \
		fi && \
		EXTRA_RUSTFLAGS=""; \
		if ldd --version 2>&1 | grep -q musl || test -f /etc/alpine-release; then \
			echo "Detected musl/Alpine - setting target-feature=-crt-static"; \
			EXTRA_RUSTFLAGS="-C target-feature=-crt-static"; \
		fi && \
		if [ -d valkey-glide/ffi ]; then \
			cd valkey-glide/ffi && \
			GLIDE_NAME=$(GLIDE_NAME) GLIDE_VERSION=$(GLIDE_VERSION) \
			RUSTFLAGS="$${RUSTFLAGS:+$$RUSTFLAGS }$$EXTRA_RUSTFLAGS" \
			CARGO_BUILD_JOBS="$${CARGO_BUILD_JOBS:-$$(nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null || echo "4")}" \
			cargo build --release --locked && cd ../..; \
		fi; \
	else \
		echo "FFI library already exists, skipping cargo build"; \
	fi

ensure-submodules:
	@echo "=== Ensuring submodules are ready ==="
	@if [ -f .gitmodules ]; then \
		if [ -d .git ]; then \
			echo "Git repository detected - using submodules"; \
			if ! git submodule update --init --recursive 2>/dev/null; then \
				echo "git submodule update failed, falling back to manual resolve"; \
				if [ ! -d "valkey-glide/.git" ] && [ ! -f "valkey-glide/.git" ]; then \
					commit=$$(git ls-tree HEAD valkey-glide 2>/dev/null | awk '{print $$3}'); \
					if [ -n "$$commit" ]; then \
						echo "Resolving submodule at commit $$commit"; \
						rm -rf valkey-glide; \
						git clone --depth 1 https://github.com/valkey-io/valkey-glide.git valkey-glide || exit 1; \
						cd valkey-glide && git fetch --depth 1 origin "$$commit" && git checkout "$$commit" && cd ..; \
					fi; \
				fi; \
			fi; \
		else \
			echo "PECL package detected - resolving submodule manually"; \
			if [ ! -d "valkey-glide/.git" ]; then \
				commit=""; \
				if [ -f .submodule-commits ]; then \
					commit=$$(grep "^valkey-glide=" .submodule-commits | head -1 | cut -d= -f2); \
				fi; \
				if [ -n "$$commit" ]; then \
					rm -rf valkey-glide; \
					git clone --depth 1 https://github.com/valkey-io/valkey-glide.git valkey-glide || exit 1; \
					cd valkey-glide && git fetch --depth 1 origin "$$commit" && git checkout "$$commit" && cd ..; \
				fi; \
			fi; \
		fi; \
	fi
	@echo "Submodules ready"

include/glide_bindings.h: valkey-glide/ffi/target/release/libglide_ffi.a ensure-submodules
	@echo "=== GENERATING HEADER FILE ==="
	@echo "DEBUG: Starting include/glide_bindings.h generation"
	@echo "DEBUG: Current directory: $$(pwd)"
	@echo "DEBUG: valkey-glide directory exists: $$([ -d valkey-glide ] && echo YES || echo NO)"
	@echo "DEBUG: valkey-glide/glide-core/src/protobuf exists: $$([ -d valkey-glide/glide-core/src/protobuf ] && echo YES || echo NO)"
	@python3 utils/remove_optional_from_proto.py || true
	@mkdir -p include
	@export PATH="$$HOME/.cargo/bin:$$PATH" && \
	if [ -f "$$HOME/.cargo/env" ]; then \
		. "$$HOME/.cargo/env"; \
	fi && \
	if ! command -v cbindgen >/dev/null 2>&1; then \
		echo "ERROR: cbindgen not found in PATH"; \
		echo "Please install cbindgen with: cargo install cbindgen"; \
		echo "Or ensure $$HOME/.cargo/bin is in your PATH"; \
		exit 1; \
	fi && \
	if [ -d valkey-glide/ffi ]; then \
		cd valkey-glide/ffi && cbindgen --output ../../include/glide_bindings.h && cd ../..; \
		echo '#ifndef GLIDE_BINDINGS_H' > include/glide_bindings_tmp.h; \
		echo '#define GLIDE_BINDINGS_H' >> include/glide_bindings_tmp.h; \
		cat include/glide_bindings.h >> include/glide_bindings_tmp.h; \
		echo '#endif /* GLIDE_BINDINGS_H */' >> include/glide_bindings_tmp.h; \
		mv include/glide_bindings_tmp.h include/glide_bindings.h; \
		echo "=== DEBUG: Copying glide_bindings.h for inspection ==="; \
		cp include/glide_bindings.h /tmp/debug_glide_bindings.h 2>/dev/null || true; \
		echo "=== DEBUG: glide_bindings.h copied to /tmp/debug_glide_bindings.h ==="; \
	fi
	@echo "=== GENERATING PROTOBUF HEADERS ==="
	@mkdir -p $(GEN_INCLUDE_DIR) $(GEN_SRC_DIR)
	@echo "DEBUG: About to generate protobuf files"
	@echo "DEBUG: PROTO_SRC_DIR = $(PROTO_SRC_DIR)"
	@echo "DEBUG: GEN_SRC_DIR = $(GEN_SRC_DIR)"
	@if command -v protoc-c >/dev/null 2>&1; then \
		echo "DEBUG: protoc-c found, generating protobuf files"; \
		for proto in $(PROTO_SRC_DIR)/*.proto; do \
			if [ -f "$$proto" ]; then \
				echo "DEBUG: Processing $$proto"; \
				protoc-c --c_out=$(GEN_SRC_DIR) --proto_path=$(PROTO_SRC_DIR) "$$proto" || echo "Failed to generate $$proto"; \
			fi; \
		done; \
		echo "DEBUG: Copying generated headers"; \
		cp $(GEN_SRC_DIR)/*.h $(GEN_INCLUDE_DIR)/ 2>/dev/null || true; \
		echo "DEBUG: Generated files:"; \
		ls -la $(GEN_SRC_DIR)/*.pb-c.* 2>/dev/null || echo "No protobuf files generated"; \
	else \
		echo "protoc-c not found"; \
	fi
	@echo "=== HEADER GENERATION COMPLETE ==="

# Override generated test target
test:
	@echo "Running ValkeyGlide tests..."
	@if [ ! -f "$(CURDIR)/modules/valkey_glide.so" ]; then \
		echo "❌ ERROR: Extension not found at $(CURDIR)/modules/valkey_glide.so"; \
		echo "Please build the extension first with: make"; \
		exit 1; \
	fi
	@if [ ! -f "tests/TestValkeyGlide.php" ]; then \
		echo "❌ ERROR: Test file not found at tests/TestValkeyGlide.php"; \
		exit 1; \
	fi
	@if [ ! -f "tests/start_valkey_with_replicas.sh" ]; then \
		echo "❌ ERROR: Setup script not found at tests/start_valkey_with_replicas.sh"; \
		exit 1; \
	fi
	@if [ ! -f "tests/create-valkey-cluster.sh" ]; then \
		echo "❌ ERROR: Setup script not found at tests/create-valkey-cluster.sh"; \
		exit 1; \
	fi
	@echo "Setting up Valkey infrastructure..."
	@echo "Starting Valkey with replicas..."
	@cd tests && ./start_valkey_with_replicas.sh
	@echo "Creating Valkey cluster..."
	@cd tests && ./create-valkey-cluster.sh
	@echo "Running PHP tests..."
	php -n -d extension=./modules/valkey_glide.so tests/TestValkeyGlide.php
	@echo "✓ Tests completed"
