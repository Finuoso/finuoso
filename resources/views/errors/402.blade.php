{{-- Laravel ships its own errors::402 page, and an exact status wins over the
     4xx fallback — so this file exists only to hand 402 to errors/4xx. --}}
@include('errors.4xx')
