/* Test-only stub for libaio.so.1 (sandbox has no apt). Native AIO is disabled
   via innodb_use_native_aio=0, so these are never meaningfully called. */
#include <errno.h>
int io_setup(int maxevents, void **ctxp) { (void)maxevents; (void)ctxp; return -ENOSYS; }
int io_submit(void *ctx, long nr, void **iocbpp) { (void)ctx; (void)nr; (void)iocbpp; return -ENOSYS; }
int io_cancel(void *ctx, void *iocb, void *result) { (void)ctx; (void)iocb; (void)result; return -ENOSYS; }
int io_getevents(void *ctx, long min_nr, long nr, void *events, void *timeout) { (void)ctx; (void)min_nr; (void)nr; (void)events; (void)timeout; return -ENOSYS; }
int io_destroy(void *ctx) { (void)ctx; return -ENOSYS; }
