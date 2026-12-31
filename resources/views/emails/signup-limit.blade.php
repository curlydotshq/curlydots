{{ $accounts }} of {{ $limit }} possible accounts were created today.
@if ($accounts >= $limit)

Nobody can create another account until midnight in Germany. Existing users can still sign in.
@endif

To change the limit, set BILLING_DAILY_SIGNUP_LIMIT.
