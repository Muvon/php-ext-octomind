# syntax=docker/dockerfile:1
ARG PHP_IMAGE
ARG FAMILY
FROM ${PHP_IMAGE} AS runtime

FROM runtime AS el9
RUN dnf --disablerepo='epel*,remi*' install -y cargo gcc clang clang-libs openssl-devel pkgconf-pkg-config binutils && dnf clean all

FROM runtime AS alpine
RUN apk add --no-cache build-base linux-headers rustup clang19-libclang openssl-dev pkgconf && \
    rustup-init -y --no-modify-path --profile minimal --default-toolchain 1.99.1
ENV PATH="/root/.cargo/bin:${PATH}" \
    BINDGEN_EXTRA_CLANG_ARGS="-resource-dir=/usr/lib/llvm19/lib/clang/19"

FROM ${FAMILY} AS build
WORKDIR /src
COPY Cargo.toml Cargo.lock ./
COPY .cargo/config.toml .cargo/
COPY native/ native/
COPY tests/fixture/ tests/fixture/
RUN cargo build --release --locked --lib
ARG FAMILY
# Reject an accidental newer glibc requirement or a GNU build labelled musl.
RUN set -eu; so=target/release/liboctomind.so; readelf -d "$so"; \
    if [ "$FAMILY" = el9 ]; then \
        required=$(readelf --version-info "$so" | grep -oE 'GLIBC_[0-9.]+' | sort -V | tail -1); \
        test -n "$required" && test "$(printf '%s\n' "$required" GLIBC_2.34 | sort -V | tail -1)" = GLIBC_2.34; \
    else \
        readelf -d "$so" | grep -F '[libc.musl-x86_64.so.1]'; \
    fi

# Load and exercise the built binary again with no compiler or -devel packages.
FROM runtime AS tested
COPY --from=build /src/target/release/liboctomind.so /tmp/octomind.so
COPY tests/codec.php tests/helpers.php /test/
COPY ci/package-extension.sh /test/
ARG PHP_VERSION
ARG PLATFORM_LABEL
ARG RELEASE_TAG
RUN test "$(php -r 'echo PHP_VERSION;')" = "$PHP_VERSION" && \
    php -n -d extension=/tmp/octomind.so /test/codec.php && \
    sh /test/package-extension.sh /tmp/octomind.so "$PLATFORM_LABEL" /release "$RELEASE_TAG" && \
    cd /release && sha256sum -c *.sha256

FROM scratch
COPY --from=tested /release/ /
