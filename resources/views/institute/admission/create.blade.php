@extends('institute.layout')
@section('title', 'New Admission')
@section('breadcrumb', 'Admissions / New')
@section('content')
@php
    $previewRoute = route('admissions.preview');
    $existingSearchUrl = route('admissions.existing-student');
    $existingDueUrl = route('admissions.existing-student-due');
    $indexRoute   = route('admissions.index');
@endphp
@include('institute.admission._create-body')
@endsection
