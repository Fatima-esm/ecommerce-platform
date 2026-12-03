package com.ecommerce.inventory.grpc;

import io.grpc.Context;
import io.grpc.Contexts;
import io.grpc.Metadata;
import io.grpc.ServerCall;
import io.grpc.ServerCallHandler;
import io.grpc.ServerInterceptor;
import io.grpc.ServerCall.Listener;
import net.devh.boot.grpc.server.interceptor.GrpcGlobalServerInterceptor;
import org.slf4j.MDC;
import org.springframework.stereotype.Component;

import java.util.UUID;

@GrpcGlobalServerInterceptor
@Component
public class RequestIdServerInterceptor implements ServerInterceptor {

    private static final Metadata.Key<String> REQUEST_ID_KEY =
            Metadata.Key.of("x-request-id", Metadata.ASCII_STRING_MARSHALLER);

    private static final Context.Key<String> REQUEST_ID_CONTEXT_KEY =
            Context.key("request-id");

    @Override
    public <ReqT, RespT> Listener<ReqT> interceptCall(
            ServerCall<ReqT, RespT> call,
            Metadata headers,
            ServerCallHandler<ReqT, RespT> next) {

        String requestId = headers.get(REQUEST_ID_KEY);

        // Accept only valid UUID values; generate one if missing or invalid.
        if (requestId == null || !isValidUuid(requestId)) {
            requestId = UUID.randomUUID().toString();
        }

        Context context = Context.current()
                .withValue(REQUEST_ID_CONTEXT_KEY, requestId);

        Listener<ReqT> listener =
                Contexts.interceptCall(context, call, headers, next);

        final String finalRequestId = requestId;

        return new ForwardingListener<>(listener, finalRequestId);
    }

    private boolean isValidUuid(String value) {
        try {
            return UUID.fromString(value).toString().equalsIgnoreCase(value);
        } catch (IllegalArgumentException exception) {
            return false;
        }
    }
    
    public static String getRequestId() {
        return REQUEST_ID_CONTEXT_KEY.get();
    }

    private static void withMdc(String requestId, Runnable action) {
        String previous = MDC.get("request_id");

        try {
            MDC.put("request_id", requestId);
            action.run();
        } finally {
            if (previous == null) {
                MDC.remove("request_id");
            } else {
                MDC.put("request_id", previous);
            }
        }
    }

    private static class ForwardingListener<ReqT>
            extends Listener<ReqT> {

        private final Listener<ReqT> delegate;
        private final String requestId;

        ForwardingListener(Listener<ReqT> delegate, String requestId) {
            this.delegate = delegate;
            this.requestId = requestId;
        }

        @Override
        public void onMessage(ReqT message) {
            withMdc(requestId, () -> delegate.onMessage(message));
        }

        @Override
        public void onHalfClose() {
            withMdc(requestId, delegate::onHalfClose);
        }

        @Override
        public void onCancel() {
            withMdc(requestId, delegate::onCancel);
        }

        @Override
        public void onComplete() {
            withMdc(requestId, delegate::onComplete);
        }

        @Override
        public void onReady() {
            withMdc(requestId, delegate::onReady);
        }
    }
}