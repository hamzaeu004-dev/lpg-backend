<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A POST with an X-Request-Id header is done only one time per user.
 * The same id sent again gets the first answer back and nothing is saved twice.
 */
class IgnoreRepeatedRequest
{
    public function handle(Request $request, Closure $next)
    {
        $key = (string) $request->header('X-Request-Id');
        if ($key === '' || strlen($key) > 64 || ! $request->isMethod('post') || ! $request->user()) {
            return $next($request);
        }
        $row = ['user_id' => $request->user()->id, 'request_key' => $key];

        // The key and the entry are saved in one transaction: both or nothing
        DB::beginTransaction();
        try {
            // A second request with the same key waits here until the first one is finished
            DB::table('request_keys')->insert($row + ['created_at' => now()]);
        } catch (UniqueConstraintViolationException $e) {
            DB::rollBack();
            $saved = DB::table('request_keys')->where($row)->first();

            return response($saved->response ?? '', $saved->status ?? 409)->header('Content-Type', 'application/json');
        }

        try {
            $response = $next($request);

            if (! $response->isSuccessful()) {
                DB::rollBack(); // failed: the same id may be tried again

                return $response;
            }

            DB::table('request_keys')->where($row)->update(['status' => $response->getStatusCode(), 'response' => $response->getContent()]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Old keys are not needed any more
        if (random_int(1, 200) === 1) {
            DB::table('request_keys')->where('created_at', '<', now()->subDays(60))->delete();
        }

        return $response;
    }
}
