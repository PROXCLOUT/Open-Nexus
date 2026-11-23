<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Job;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

abstract class ApiController extends AbstractController
{
    protected function accepted(Job $job): JsonResponse
    {
        return $this->json($job->toArray(), 202, ['Location' => '/api/v1/jobs/'.$job->getId()]);
    }

    /** "Plan, then confirm": without `confirm: true` answer with the plan (200), otherwise start the job (202). */
    protected function planOrJob(Request $request, Plan $plan, \Closure $enqueue): JsonResponse
    {
        return Body::from($request)->confirmed() ? $this->accepted($enqueue()) : $this->json($plan->toArray());
    }
}
