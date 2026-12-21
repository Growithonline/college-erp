@extends('staff.layout')
@section('title', 'Full Admission Form')
@section('breadcrumb', 'Admissions / Full Form')
@section('content')
@php
    $previewRoute = route('staff.admissions.store');
    $existingSearchUrl = route('staff.admissions.existing-student');
    $existingDueUrl = route('staff.admissions.existing-student-due');
    $indexRoute   = route('staff.admissions.index');
@endphp
@include('institute.admission._create-body')
@endsection
