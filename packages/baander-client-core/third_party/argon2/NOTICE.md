# Argon2 reference implementation

`include` and `src` hold the sources that an Argon2 library needs, vendored from
[the reference implementation](https://github.com/P-H-C/phc-winner-argon2), release `20190702`,
commit `62358ba2123abd17fccf2a108a301d4b52c01a7c`. The archive of that release,
`https://github.com/P-H-C/phc-winner-argon2/archive/refs/tags/20190702.tar.gz`, has the SHA-256
`daf972a89577f8772602bf2eb38b6a3dd3d922bf5724d45e7f9589b5e830442c`.

The files are unmodified. Left out are the command line program, the tests and benchmarks, the threads,
which `ARGON2_NO_THREADS` replaces, and `opt.c`, the variant for x86 processors with SSE.

`LICENSE` is the upstream file. The code is available under CC0 1.0 or the Apache License 2.0, and Bånder
uses it under the Apache License 2.0.
