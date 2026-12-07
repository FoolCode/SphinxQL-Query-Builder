# Current Manticore Search with Buddy, for the MANTICORE_CURRENT CI lane.
#
# Pinned by digest (the multi-arch index of the 32.1.3 tag) so CI only moves
# when this line is bumped on purpose. Buddy ships in the stock image, so
# SHOW VERSION, CALL QSUGGEST and CALL AUTOCOMPLETE are available.
ARG MANTICORE_IMAGE=manticoresearch/manticore:32.1.3@sha256:759aa5e08594ffd52bc5a5b1f77254794ffe93f893237ed0cad133addca110bf

# Build the test UDF against the sphinxudf.h shipped with this exact daemon, so
# its SPH_UDF_VERSION always matches.
FROM ${MANTICORE_IMAGE} AS udf
RUN apt-get update \
    && apt-get install -y --no-install-recommends gcc libc6-dev \
    && rm -rf /var/lib/apt/lists/*
COPY tests/s3_test_udf.c /tmp/test_udf.c
RUN gcc -shared -fPIC -I/usr/include/manticore -o /tmp/test_udf.so /tmp/test_udf.c

FROM ${MANTICORE_IMAGE}
COPY --from=udf /tmp/test_udf.so /usr/local/lib/manticore/test_udf.so
COPY tests/manticore-current.conf /etc/manticoresearch/manticore.conf

EXPOSE 9307 9312
