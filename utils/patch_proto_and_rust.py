import os
import re
import sys
from pathlib import Path

def log_message(message, level="INFO"):
    """Simple logging function"""
    print(f"[{level}] {message}")

def create_backup(filepath):
    """Create a backup of the file before modifying"""
    backup_path = f"{filepath}.backup"
    if not os.path.exists(backup_path):
        try:
            with open(filepath, 'r') as src, open(backup_path, 'w') as dst:
                dst.write(src.read())
            log_message(f"Created backup: {backup_path}")
        except Exception as e:
            log_message(f"Warning: Could not create backup for {filepath}: {e}", "WARN")

def remove_optional_from_proto(directory):
    """Remove 'optional' keyword from protobuf files"""
    proto_file_pattern = re.compile(r'.*\.proto$')
    files_modified = 0

    log_message(f"Scanning protobuf files in: {directory}")

    for root, _, files in os.walk(directory):
        for file in files:
            if proto_file_pattern.match(file):
                filepath = os.path.join(root, file)

                try:
                    with open(filepath, 'r') as f:
                        content = f.read()

                    # Check if file needs modification
                    if 'optional ' in content:
                        create_backup(filepath)
                        new_content = re.sub(r'\boptional\s+', '', content)

                        with open(filepath, 'w') as f:
                            f.write(new_content)

                        log_message(f"Updated protobuf: {filepath}")
                        files_modified += 1
                    else:
                        log_message(f"No changes needed: {filepath}")

                except Exception as e:
                    log_message(f"Error processing {filepath}: {e}", "ERROR")
                    return False

    log_message(f"Modified {files_modified} protobuf files")
    return True

def patch_rust_types_rs(rust_types_file):
    """Patch the Rust types.rs file to fix type mismatches between protobuf and Rust code.

    Fixes several fields that changed from Option<T> to T in protobuf:
    - tcp_nodelay: Option<bool> -> bool
    - read_only: Option<bool> -> bool
    - pubsub_reconciliation_interval_ms: Option<u32> -> u32
    - jitter_percent: Option<u32> -> u32
    - refresh_interval_seconds: Option<u32> -> u32
    - compression_level: Option<i32> -> i32
    - max_decompressed_size: Option<u64> -> u64
    - client_side_cache.eviction_policy: Option<EnumOrUnknown> -> EnumOrUnknown
    """

    if not os.path.exists(rust_types_file):
        log_message(f"Rust types file not found: {rust_types_file}", "ERROR")
        return False

    log_message(f"Patching Rust file: {rust_types_file}")

    try:
        with open(rust_types_file, 'r') as f:
            content = f.read()

        needs_patching = False
        new_content = content

        # Fix tcp_nodelay: changed from Option<bool> to bool
        tcp_nodelay_pattern = r'let tcp_nodelay = value\.tcp_nodelay\.unwrap_or\(true\);'
        tcp_nodelay_replacement = 'let tcp_nodelay = value.tcp_nodelay;'
        if re.search(tcp_nodelay_pattern, content):
            create_backup(rust_types_file)
            new_content = re.sub(tcp_nodelay_pattern, tcp_nodelay_replacement, new_content)
            needs_patching = True
            log_message("Applied tcp_nodelay patch")

        # Fix read_only: changed from Option<bool> to bool
        read_only_pattern = r'let read_only = value\.read_only\.unwrap_or\(false\);'
        read_only_replacement = 'let read_only = value.read_only;'
        if re.search(read_only_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(read_only_pattern, read_only_replacement, new_content)
            needs_patching = True
            log_message("Applied read_only patch")

        # Fix pubsub_reconciliation_interval_ms: changed from Option<u32> to u32
        pubsub_pattern = r'value\.pubsub_reconciliation_interval_ms\.filter\(\|&v\| v != 0\);'
        pubsub_replacement = 'if value.pubsub_reconciliation_interval_ms != 0 { Some(value.pubsub_reconciliation_interval_ms) } else { None };'
        if re.search(pubsub_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(pubsub_pattern, pubsub_replacement, new_content)
            needs_patching = True
            log_message("Applied pubsub_reconciliation_interval_ms patch")

        # Fix jitter_percent: changed from Option<u32> to u32
        jitter_pattern = r'jitter_percent:\s*strategy\.jitter_percent,'
        jitter_replacement = 'jitter_percent: Some(strategy.jitter_percent),'
        if re.search(jitter_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(jitter_pattern, jitter_replacement, new_content)
            needs_patching = True
            log_message("Applied jitter_percent patch")

        # Fix refresh_interval_seconds: changed from Option<u32> to u32
        # Match the `refresh_interval_seconds,` shorthand field inside the
        # `IamAuthenticationConfig { ... }` struct literal, tolerating any fields
        # that follow it (e.g. `credentials_provider: None,`). Idempotent: once
        # patched the field reads `refresh_interval_seconds: Some(...)` and no
        # longer matches the bare-shorthand pattern below.
        # 0 is the value of an unset field and never a valid interval, so it
        # maps to None and the core's default interval applies. Also matches the
        # `Some(refresh_interval_seconds)` form an earlier version of this script
        # wrote, so an already-patched tree is upgraded.
        refresh_pattern = r'\brefresh_interval_seconds(?:: Some\(refresh_interval_seconds\))?,'
        refresh_replacement = 'refresh_interval_seconds: none_if_zero(refresh_interval_seconds),'
        if re.search(refresh_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(refresh_pattern, refresh_replacement, new_content)
            needs_patching = True
            log_message("Applied refresh_interval_seconds patch")

        # Fix compression_level: changed from Option<i32> to i32
        # Matches both the struct-literal form and the CompressionConfig builder form.
        compression_pattern = r'(compression_level:\s*|\.with_compression_level\()proto_config\.compression_level\b'
        compression_replacement = r'\1Some(proto_config.compression_level)'
        if re.search(compression_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(compression_pattern, compression_replacement, new_content)
            needs_patching = True
            log_message("Applied compression_level patch")

        # Fix max_decompressed_size: changed from Option<u64> to u64
        max_decompressed_pattern = r'(max_decompressed_size:\s*)?proto_config\s*\n?\s*\.max_decompressed_size\s*\n?\s*\.map\(\|size\| size as usize\)'
        max_decompressed_replacement = '''\\1if proto_config.max_decompressed_size != 0 {
                    Some(proto_config.max_decompressed_size as usize)
                } else {
                    None
                }'''
        if re.search(max_decompressed_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(max_decompressed_pattern, max_decompressed_replacement, new_content)
            needs_patching = True
            log_message("Applied max_decompressed_size patch")

        # Fix client_side_cache.eviction_policy: changed from Option<EnumOrUnknown> to EnumOrUnknown
        eviction_pattern = (
            r'eviction_policy:\s*proto_cache\s*'
            r'\.eviction_policy\s*'
            r'\.and_then\(\|enum_or_unknown\|\s*enum_or_unknown\.enum_value\(\)\.ok\(\)\)'
        )
        eviction_replacement = (
            'eviction_policy: proto_cache\n'
            '                    .eviction_policy\n'
            '                    .enum_value()\n'
            '                    .ok()'
        )
        if re.search(eviction_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(eviction_pattern, eviction_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied eviction_policy patch")

        # Fix client_cert_path: changed from Option<Chars> to Chars (proto3 optional stripped).
        # The generated field is now a plain `Chars`, so treat an empty string as "unset".
        client_cert_path_pattern = (
            r'let client_cert_path = value\s*'
            r'\.client_cert_path\s*'
            r'\.as_ref\(\)\s*'
            r'\.filter\(\|p\| !p\.is_empty\(\)\)\s*'
            r'\.map\(\|p\| p\.to_string\(\)\);'
        )
        client_cert_path_replacement = (
            'let client_cert_path = Some(value.client_cert_path.to_string())'
            '.filter(|p| !p.is_empty());'
        )
        if re.search(client_cert_path_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(
                client_cert_path_pattern, client_cert_path_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied client_cert_path patch")

        # Fix client_key_path: changed from Option<Chars> to Chars (proto3 optional stripped).
        client_key_path_pattern = (
            r'let client_key_path = value\s*'
            r'\.client_key_path\s*'
            r'\.as_ref\(\)\s*'
            r'\.filter\(\|p\| !p\.is_empty\(\)\)\s*'
            r'\.map\(\|p\| p\.to_string\(\)\);'
        )
        client_key_path_replacement = (
            'let client_key_path = Some(value.client_key_path.to_string())'
            '.filter(|p| !p.is_empty());'
        )
        if re.search(client_key_path_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(
                client_key_path_pattern, client_key_path_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied client_key_path patch")

        # Fix unix_socket_path: changed from Option<PathBuf source> to a plain
        # Chars (proto3 optional stripped). The struct field stays Option<PathBuf>,
        # so build it from the now-non-Option value, treating an empty string as
        # unset (an empty path must stay None so client creation rejects it).
        unix_socket_path_pattern = (
            r'unix_socket_path: value\s*'
            r'\.unix_socket_path\s*'
            r'\.as_ref\(\)\s*'
            r'\.map\(\|path\| PathBuf::from\(&\*\*path\)\),'
        )
        unix_socket_path_replacement = (
            'unix_socket_path: Some(PathBuf::from(&*value.unix_socket_path))\n'
            '                .filter(|p| !p.as_os_str().is_empty()),'
        )
        if re.search(unix_socket_path_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(
                unix_socket_path_pattern, unix_socket_path_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied unix_socket_path patch")

        # Fix the proto test initializer: `protobuf::NodeAddress` in-tree tests
        # still wrap unix_socket_path in Some(...), which no longer compiles once
        # the field is a plain Chars. Only the proto type is affected; the
        # crate::client::NodeAddress struct keeps Option<PathBuf>.
        proto_uds_init_pattern = (
            r'(protobuf::NodeAddress \{\s*)'
            r'unix_socket_path: Some\(path\.into\(\)\),'
        )
        proto_uds_init_replacement = r'\1unix_socket_path: path.into(),'
        if re.search(proto_uds_init_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(
                proto_uds_init_pattern, proto_uds_init_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied proto NodeAddress test-initializer patch")

        # Fix cert_reload.interval_seconds: changed from Option<u32> to u32.
        cert_reload_interval_pattern = r'interval_seconds: proto_reload\.interval_seconds\.filter\(\|&s\| s != 0\),'
        cert_reload_interval_replacement = 'interval_seconds: none_if_zero(proto_reload.interval_seconds),'
        if re.search(cert_reload_interval_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(
                cert_reload_interval_pattern, cert_reload_interval_replacement, new_content)
            needs_patching = True
            log_message("Applied cert_reload.interval_seconds patch")

        # Fix recovery_requests_queue_size: changed from Option<u32> to u32.
        # The PHP extension sends the queue size plus 1, so a wire 0 stays "unset"
        # (core default) and an explicit size of 0 (queue disabled) can be sent as 1.
        # The pattern also matches the older none_if_zero(...) patch so that an
        # already-patched tree is updated.
        recovery_queue_pattern = (
            r'let recovery_requests_queue_size = '
            r'(?:value\.recovery_requests_queue_size|none_if_zero\(value\.recovery_requests_queue_size\));'
        )
        recovery_queue_replacement = 'let recovery_requests_queue_size = value.recovery_requests_queue_size.checked_sub(1);'
        if re.search(recovery_queue_pattern, new_content):
            if not needs_patching:
                create_backup(rust_types_file)
            new_content = re.sub(recovery_queue_pattern, recovery_queue_replacement, new_content)
            needs_patching = True
            log_message("Applied recovery_requests_queue_size patch")

        if needs_patching:
            with open(rust_types_file, 'w') as f:
                f.write(new_content)
            log_message(f"Successfully patched Rust types file: {rust_types_file}")
            return True
        else:
            log_message(f"File already patched: {rust_types_file}")
            return True

    except Exception as e:
        log_message(f"Error patching {rust_types_file}: {e}", "ERROR")
        return False

def verify_rust_patch(rust_types_file):
    """Verify that the Rust patch was applied correctly"""
    try:
        with open(rust_types_file, 'r') as f:
            content = f.read()

        # Check for the fixed patterns
        tcp_nodelay_fixed = 'let tcp_nodelay = value.tcp_nodelay;' in content
        read_only_fixed = 'let read_only = value.read_only;' in content
        pubsub_fixed = 'if value.pubsub_reconciliation_interval_ms != 0 { Some(value.pubsub_reconciliation_interval_ms) } else { None }' in content
        jitter_fixed = 'Some(strategy.jitter_percent)' in content
        refresh_fixed = 'refresh_interval_seconds: none_if_zero(refresh_interval_seconds)' in content
        compression_fixed = 'Some(proto_config.compression_level)' in content
        max_decompressed_fixed = 'if proto_config.max_decompressed_size != 0' in content
        eviction_fixed = '.enum_value()' in content and '.and_then(|enum_or_unknown|' not in content
        client_cert_path_fixed = 'Some(value.client_cert_path.to_string()).filter(|p| !p.is_empty())' in content
        client_key_path_fixed = 'Some(value.client_key_path.to_string()).filter(|p| !p.is_empty())' in content
        unix_socket_path_fixed = 'Some(PathBuf::from(&*value.unix_socket_path))' in content
        proto_uds_init_fixed = 'unix_socket_path: Some(path.into())' not in content
        cert_reload_interval_fixed = 'interval_seconds: none_if_zero(proto_reload.interval_seconds)' in content
        recovery_queue_fixed = 'let recovery_requests_queue_size = value.recovery_requests_queue_size.checked_sub(1);' in content

        all_fixed = (tcp_nodelay_fixed and pubsub_fixed and jitter_fixed and
                     refresh_fixed and compression_fixed and read_only_fixed and
                     max_decompressed_fixed and eviction_fixed and
                     client_cert_path_fixed and client_key_path_fixed and
                     unix_socket_path_fixed and
                     proto_uds_init_fixed and
                     cert_reload_interval_fixed and recovery_queue_fixed)

        if all_fixed:
            log_message("Rust patch verification: SUCCESS")
            return True
        else:
            missing = []
            if not tcp_nodelay_fixed:
                missing.append("tcp_nodelay fix")
            if not read_only_fixed:
                missing.append("read_only fix")
            if not pubsub_fixed:
                missing.append("pubsub_reconciliation_interval_ms fix")
            if not jitter_fixed:
                missing.append("jitter_percent fix")
            if not refresh_fixed:
                missing.append("refresh_interval_seconds fix")
            if not compression_fixed:
                missing.append("compression_level fix")
            if not max_decompressed_fixed:
                missing.append("max_decompressed_size fix")
            if not eviction_fixed:
                missing.append("eviction_policy fix")
            if not client_cert_path_fixed:
                missing.append("client_cert_path fix")
            if not client_key_path_fixed:
                missing.append("client_key_path fix")
            if not unix_socket_path_fixed:
                missing.append("unix_socket_path fix")
            if not proto_uds_init_fixed:
                missing.append("proto NodeAddress test-initializer fix")
            if not cert_reload_interval_fixed:
                missing.append("cert_reload.interval_seconds fix")
            if not recovery_queue_fixed:
                missing.append("recovery_requests_queue_size fix")
            log_message(f"Rust patch verification: FAILED - Missing: {', '.join(missing)}", "ERROR")
            return False

    except Exception as e:
        log_message(f"Error verifying patch: {e}", "ERROR")
        return False

def patch_ffi_lib_rs(ffi_lib_file):
    """Patch the FFI lib.rs file to fix type mismatches after removing 'optional' from protos.

    The upstream lib.rs wraps assignments in Some() for fields that were optional in proto.
    After stripping 'optional', those fields become plain T, so Some() must be removed.

    Fixes:
    - strategy.jitter_percent = Some(...) -> direct assignment
    - request.tcp_nodelay = Some(enabled) -> request.tcp_nodelay = enabled
    - request.read_only = Some(enabled) -> request.read_only = enabled
    - request.pubsub_reconciliation_interval_ms = Some(...) -> direct assignment
    - config.compression_level = Some(...) -> direct assignment
    - iam_creds.refresh_interval_seconds = Some(...) -> direct assignment
    - config.eviction_policy = Some(...) -> direct assignment
    """

    if not os.path.exists(ffi_lib_file):
        log_message(f"FFI lib.rs file not found: {ffi_lib_file}", "ERROR")
        return False

    log_message(f"Patching FFI lib.rs file: {ffi_lib_file}")

    try:
        with open(ffi_lib_file, 'r') as f:
            content = f.read()

        needs_patching = False
        new_content = content

        # Fix jitter_percent: Some(value as u32,) -> value as u32
        jitter_pattern = (
            r'strategy\.jitter_percent = Some\(\s*\n'
            r'\s*jitter\s*\n'
            r'\s*\.as_u64\(\)\s*\n'
            r'\s*\.ok_or_else\(\|\| "jitter_percent must be a positive integer"\.to_string\(\)\)\?\s*\n'
            r'\s*as u32,\s*\n'
            r'\s*\);'
        )
        jitter_replacement = (
            'strategy.jitter_percent = jitter\n'
            '                    .as_u64()\n'
            '                    .ok_or_else(|| "jitter_percent must be a positive integer".to_string())?\n'
            '                    as u32;'
        )
        if re.search(jitter_pattern, content):
            create_backup(ffi_lib_file)
            new_content = re.sub(jitter_pattern, jitter_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI jitter_percent patch")

        # Fix tcp_nodelay: Some(enabled) -> enabled
        tcp_pattern = r'request\.tcp_nodelay = Some\(enabled\);'
        tcp_replacement = 'request.tcp_nodelay = enabled;'
        if re.search(tcp_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(tcp_pattern, tcp_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI tcp_nodelay patch")

        # Fix read_only: Some(enabled) -> enabled
        read_only_pattern = r'request\.read_only = Some\(enabled\);'
        read_only_replacement = 'request.read_only = enabled;'
        if re.search(read_only_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(read_only_pattern, read_only_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI read_only patch")

        # Fix pubsub_reconciliation_interval_ms: Some(interval_ms) -> interval_ms
        pubsub_pattern = r'request\.pubsub_reconciliation_interval_ms = Some\(interval_ms\);'
        pubsub_replacement = 'request.pubsub_reconciliation_interval_ms = interval_ms;'
        if re.search(pubsub_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(pubsub_pattern, pubsub_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI pubsub_reconciliation_interval_ms patch")

        # Fix compression_level: Some(level_val) -> level_val
        compression_pattern = r'config\.compression_level = Some\(level_val\);'
        compression_replacement = 'config.compression_level = level_val;'
        if re.search(compression_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(compression_pattern, compression_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI compression_level patch")

        # Fix refresh_interval_seconds: Some(interval_val) -> interval_val
        refresh_pattern = r'iam_creds\.refresh_interval_seconds = Some\(interval_val\);'
        refresh_replacement = 'iam_creds.refresh_interval_seconds = interval_val;'
        if re.search(refresh_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(refresh_pattern, refresh_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI refresh_interval_seconds patch")

        # Fix eviction_policy: Some(::protobuf::EnumOrUnknown::new(policy_enum)) -> ::protobuf::EnumOrUnknown::new(policy_enum)
        eviction_pattern = r'config\.eviction_policy = Some\(::protobuf::EnumOrUnknown::new\(policy_enum\)\);'
        eviction_replacement = 'config.eviction_policy = ::protobuf::EnumOrUnknown::new(policy_enum);'
        if re.search(eviction_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(eviction_pattern, eviction_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI eviction_policy patch")

        # Fix credential_provider_key.is_some(): the proto3-optional string is now a
        # plain Chars, so test emptiness instead of Option-ness.
        cred_key_is_some_pattern = r'(\w+)\.credential_provider_key\.is_some\(\)'
        cred_key_is_some_replacement = r'!\1.credential_provider_key.is_empty()'
        if re.search(cred_key_is_some_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(cred_key_is_some_pattern, cred_key_is_some_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI credential_provider_key patch")

        # Fix unix_socket_path assignment: Some(path.into()) -> path.into()
        # (field is now a plain Chars after optional-stripping).
        uds_assign_pattern = r'node_address\.unix_socket_path = Some\(path\.into\(\)\);'
        uds_assign_replacement = 'node_address.unix_socket_path = path.into();'
        if re.search(uds_assign_pattern, new_content):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(uds_assign_pattern, uds_assign_replacement, new_content)
            needs_patching = True
            log_message("Applied FFI unix_socket_path assignment patch")

        # Fix unix_socket_path read: proto_addr.unix_socket_path.as_deref().map(PathBuf::from)
        # -> build Option<PathBuf> from the now-non-Option Chars, empty = None.
        uds_read_pattern = (
            r'unix_socket_path: proto_addr\s*'
            r'\.unix_socket_path\s*'
            r'\.as_deref\(\)\s*'
            r'\.map\(std::path::PathBuf::from\),'
        )
        uds_read_replacement = (
            'unix_socket_path: Some(std::path::PathBuf::from(&*proto_addr.unix_socket_path))\n'
            '            .filter(|p| !p.as_os_str().is_empty()),'
        )
        if re.search(uds_read_pattern, new_content, re.DOTALL):
            if not needs_patching:
                create_backup(ffi_lib_file)
            new_content = re.sub(uds_read_pattern, uds_read_replacement, new_content, flags=re.DOTALL)
            needs_patching = True
            log_message("Applied FFI unix_socket_path read patch")

        if needs_patching:
            with open(ffi_lib_file, 'w') as f:
                f.write(new_content)
            log_message(f"Successfully patched FFI lib.rs: {ffi_lib_file}")
            return True
        else:
            log_message(f"FFI lib.rs already patched: {ffi_lib_file}")
            return True

    except Exception as e:
        log_message(f"Error patching {ffi_lib_file}: {e}", "ERROR")
        return False

def verify_ffi_patch(ffi_lib_file):
    """Verify that the FFI lib.rs patch was applied correctly"""
    try:
        with open(ffi_lib_file, 'r') as f:
            content = f.read()

        checks = {
            "jitter_percent": 'strategy.jitter_percent = Some(' not in content,
            "tcp_nodelay": 'request.tcp_nodelay = Some(enabled)' not in content,
            "read_only": 'request.read_only = Some(enabled)' not in content,
            "pubsub_reconciliation_interval_ms": 'request.pubsub_reconciliation_interval_ms = Some(interval_ms)' not in content,
            "compression_level": 'config.compression_level = Some(level_val)' not in content,
            "refresh_interval_seconds": 'iam_creds.refresh_interval_seconds = Some(interval_val)' not in content,
            "eviction_policy": 'config.eviction_policy = Some(::protobuf::EnumOrUnknown::new(policy_enum))' not in content,
            "credential_provider_key": '.credential_provider_key.is_some()' not in content,
            "unix_socket_path assignment": 'node_address.unix_socket_path = Some(path.into())' not in content,
            "unix_socket_path read": '.map(std::path::PathBuf::from),' not in content,
        }

        missing = [name for name, fixed in checks.items() if not fixed]

        if not missing:
            log_message("FFI lib.rs patch verification: SUCCESS")
            return True
        else:
            log_message(f"FFI lib.rs patch verification: FAILED - Still has Some() for: {', '.join(missing)}", "ERROR")
            return False

    except Exception as e:
        log_message(f"Error verifying FFI patch: {e}", "ERROR")
        return False

def patch_ffi_pool_rs(pool_ffi_file):
    """Patch ffi/src/pool_ffi.rs for fields that lost `optional` in the proto.

    pool_ffi.rs guards pool creation against a credential_provider_key. After
    optional-stripping that proto3 field is a plain Chars, so `.is_some()` no
    longer exists -- test emptiness instead.
    """
    if not os.path.exists(pool_ffi_file):
        log_message(f"FFI pool_ffi.rs file not found: {pool_ffi_file}", "WARN")
        return True

    log_message(f"Patching FFI pool_ffi.rs file: {pool_ffi_file}")
    try:
        with open(pool_ffi_file, 'r') as f:
            content = f.read()

        pattern = r'(\w+)\.credential_provider_key\.is_some\(\)'
        replacement = r'!\1.credential_provider_key.is_empty()'
        if re.search(pattern, content):
            create_backup(pool_ffi_file)
            new_content = re.sub(pattern, replacement, content)
            with open(pool_ffi_file, 'w') as f:
                f.write(new_content)
            log_message("Applied pool_ffi credential_provider_key patch")
        else:
            log_message("FFI pool_ffi.rs already patched (or no matching site)")
        return True
    except Exception as e:
        log_message(f"Error patching {pool_ffi_file}: {e}", "ERROR")
        return False


def main():
    """Main function to run all patching operations.

    This script patches protobuf files and Rust code to fix type mismatches
    that occur when protobuf 'optional' fields are removed, causing them to
    change from Option<T> to T in the generated Rust code.
    """
    log_message("Starting build-time patching process for protobuf and Rust files")

    # Base directory (relative to script location)
    base_dir = Path(__file__).parent.parent

    # Define paths
    protobuf_directory = base_dir / "valkey-glide" / "glide-core" / "src" / "protobuf"
    rust_types_file = base_dir / "valkey-glide" / "glide-core" / "src" / "client" / "types.rs"
    ffi_lib_file = base_dir / "valkey-glide" / "ffi" / "src" / "lib.rs"
    pool_ffi_file = base_dir / "valkey-glide" / "ffi" / "src" / "pool_ffi.rs"

    success = True

    # Step 1: Remove optional from protobuf files
    log_message("=== Phase 1: Patching Protobuf Files ===")
    if protobuf_directory.exists():
        if not remove_optional_from_proto(str(protobuf_directory)):
            success = False
    else:
        log_message(f"Protobuf directory not found: {protobuf_directory}", "ERROR")
        success = False

    # Step 2: Patch Rust types.rs
    log_message("=== Phase 2: Patching Rust Code (types.rs) ===")
    if rust_types_file.exists():
        if not patch_rust_types_rs(str(rust_types_file)):
            success = False
        else:
            # Verify the patch
            if not verify_rust_patch(str(rust_types_file)):
                success = False
    else:
        log_message(f"Rust types file not found: {rust_types_file}", "ERROR")
        success = False

    # Step 3: Patch FFI lib.rs
    log_message("=== Phase 3: Patching FFI Code (lib.rs) ===")
    if ffi_lib_file.exists():
        if not patch_ffi_lib_rs(str(ffi_lib_file)):
            success = False
        else:
            if not verify_ffi_patch(str(ffi_lib_file)):
                success = False
    else:
        log_message(f"FFI lib.rs file not found: {ffi_lib_file}", "WARN")

    # Step 4: Patch FFI pool_ffi.rs
    log_message("=== Phase 4: Patching FFI Code (pool_ffi.rs) ===")
    if not patch_ffi_pool_rs(str(pool_ffi_file)):
        success = False

    # Summary
    if success:
        log_message("=== Build-time patching for protobuf and Rust files completed successfully ===")
        return 0
    else:
        log_message("=== Build-time patching for protobuf and Rust files completed with errors ===", "ERROR")
        return 1

# Usage
if __name__ == "__main__":
    sys.exit(main())
